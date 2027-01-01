<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// POST endpoint for the Docker tab checkboxes and the settings page. Unraid rejects any POST
// without the page's csrf_token before this file runs; jQuery's $.post adds it on Unraid pages.
//
//   action=toggle    container=<name> enabled=1|0
//   action=settings  interval=<minutes> notify=all|failures|none window=<window, empty: any time>
//                    tab_view=all|advanced
//   action=container container=<name> window=<'' (global) | any | window> precheck=host|container
//                    script=<pre-update check script, empty: none>
//   action=test      container=<name> precheck=host|container script=<script>: run it once, now
//   action=check     run a check now

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Hooks.php';
require_once __DIR__ . '/Window.php';

use DockerAutoUpdate\Config;
use DockerAutoUpdate\Hooks;
use DockerAutoUpdate\Window;

const DAU_WAKE = '/var/run/docker-auto-update/wake';

function dau_reply(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

/** make the background loop check now instead of after its interval */
function dau_wake(): void
{
    @mkdir(dirname(DAU_WAKE), 0755, true);
    @touch(DAU_WAKE);
}

/** @return array{0:string, 1:string, 2:string} a container's window, where its check runs, its script */
function dau_container_input(): array
{
    $window = (string) ($_POST['window'] ?? '');
    $normal = Config::normalizeContainerWindow($window);
    if ($normal === '' && trim($window) !== '') {
        dau_reply(400, ['error' => 'invalid update window']);
    }
    $where = (string) ($_POST['precheck'] ?? 'host');
    if (!in_array($where, Config::PRECHECK, true)) {
        dau_reply(400, ['error' => 'invalid place for the pre-update check']);
    }
    $script = (string) ($_POST['script'] ?? '');
    if (strlen($script) > Config::PRECHECK_MAX) {
        dau_reply(400, ['error' => 'the pre-update check is too long']);
    }
    return [$normal, $where, $script];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    dau_reply(405, ['error' => 'POST only']);
}

$config = new Config();
try {
    switch ($_POST['action'] ?? '') {
        case 'toggle':
            $name = (string) ($_POST['container'] ?? '');
            if (!Config::isValidName($name)) {
                dau_reply(400, ['error' => 'invalid container name']);
            }
            $on = ($_POST['enabled'] ?? '') === '1';
            $saved = $config->update(function (array $current) use ($name, $on): array {
                $current['CONTAINERS'] = array_values(array_diff($current['CONTAINERS'], [$name]));
                if ($on) {
                    $current['CONTAINERS'][] = $name;
                }
                return $current;
            });
            if ($on) {
                dau_wake();
            }
            dau_reply(200, ['containers' => $saved['CONTAINERS']]);
            // no break: dau_reply exits
        case 'settings':
            $interval = (int) ($_POST['interval'] ?? 0);
            $notify = (string) ($_POST['notify'] ?? '');
            $view = (string) ($_POST['tab_view'] ?? '');
            $window = Window::normalize((string) ($_POST['window'] ?? ''));
            if (!in_array($interval, Config::INTERVALS, true) || !in_array($notify, Config::NOTIFY, true)
                || !in_array($view, Config::TAB_VIEW, true)) {
                dau_reply(400, ['error' => 'invalid settings']);
            }
            if ($window === null) {
                dau_reply(400, ['error' => 'invalid update window']);
            }
            $saved = $config->update(function (array $current) use ($interval, $notify, $window, $view): array {
                $current['INTERVAL'] = $interval;
                $current['NOTIFY'] = $notify;
                $current['WINDOW'] = $window;
                $current['TAB_VIEW'] = $view;
                return $current;
            });
            dau_wake();
            dau_reply(200, ['config' => $saved]);
            // no break: dau_reply exits
        case 'container':
            $name = (string) ($_POST['container'] ?? '');
            [$window, $where, $script] = dau_container_input();
            if (!Config::isValidName($name)) {
                dau_reply(400, ['error' => 'invalid container name']);
            }
            $config->savePrecheck($name, $script);
            $saved = $config->update(function (array $current) use ($name, $window, $where): array {
                $current['OPTIONS'][$name] = ['window' => $window, 'precheck' => $where];
                return $current;
            });
            dau_wake();
            dau_reply(200, ['options' => Config::options($saved, $name), 'script' => $config->precheck($name)]);
            // no break: dau_reply exits
        case 'test':
            $name = (string) ($_POST['container'] ?? '');
            [, $where, $script] = dau_container_input();
            if (!Config::isValidName($name)) {
                dau_reply(400, ['error' => 'invalid container name']);
            }
            if (trim($script) === '') {
                dau_reply(400, ['error' => 'the script is empty']);
            }
            $state = Hooks::state($name);
            if ($where === 'container' && ($state['status'] ?? '') !== 'running') {
                dau_reply(400, ['error' => "$name is not running, so a check inside it cannot run"]);
            }
            $image = (string) shell_exec('docker inspect --format ' . escapeshellarg('{{.Config.Image}}') . ' ' . escapeshellarg($name) . ' 2>/dev/null');
            $started = microtime(true);
            $result = Hooks::precheck($name, trim($image), str_replace("\r\n", "\n", $script), $where);
            dau_reply(200, $result + [
                'verdict' => Hooks::describe($result['code']),
                'seconds' => round(microtime(true) - $started, 1),
            ]);
            // no break: dau_reply exits
        case 'check':
            dau_wake();
            dau_reply(200, ['ok' => true]);
            // no break: dau_reply exits
        default:
            dau_reply(400, ['error' => 'unknown action']);
    }
} catch (Throwable $e) {
    dau_reply(500, ['error' => $e->getMessage()]);
}
