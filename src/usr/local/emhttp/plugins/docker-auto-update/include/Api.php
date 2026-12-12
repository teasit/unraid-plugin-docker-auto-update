<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// POST endpoint for the Docker tab checkboxes and the settings page. Unraid rejects any POST
// without the page's csrf_token before this file runs; jQuery's $.post adds it on Unraid pages.
//
//   action=toggle    container=<name> enabled=1|0
//   action=settings  interval=<minutes> notify=all|failures|none
//   action=check     run a check now

require_once __DIR__ . '/Config.php';

use DockerAutoUpdate\Config;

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
            if (!in_array($interval, Config::INTERVALS, true) || !in_array($notify, Config::NOTIFY, true)) {
                dau_reply(400, ['error' => 'invalid settings']);
            }
            $saved = $config->update(function (array $current) use ($interval, $notify): array {
                $current['INTERVAL'] = $interval;
                $current['NOTIFY'] = $notify;
                return $current;
            });
            dau_wake();
            dau_reply(200, ['config' => $saved]);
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
