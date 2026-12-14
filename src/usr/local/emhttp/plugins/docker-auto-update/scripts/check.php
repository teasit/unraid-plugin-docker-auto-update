#!/usr/bin/php -q
<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// One pass over the containers that have auto-update switched on: ask the registry for the tag's
// current digest and, when the container is behind, recreate it with Unraid's own update script
// (the same one the Docker tab's "apply update" link runs). Started by scripts/daemon.
//
// An update only starts inside the container's update window and when its pre-update check (if
// it has one) exits 0. A container that was healthy before the update must be healthy again
// afterwards, or a warning goes out. When a container waits for its window, the time the window
// opens is written to /var/run/docker-auto-update/next so the loop wakes up for it.

require_once __DIR__ . '/../include/Config.php';
require_once __DIR__ . '/../include/Decision.php';
require_once __DIR__ . '/../include/State.php';
require_once __DIR__ . '/../include/Window.php';
require_once __DIR__ . '/../include/Hooks.php';

use DockerAutoUpdate\Config;
use DockerAutoUpdate\Decision;
use DockerAutoUpdate\Hooks;
use DockerAutoUpdate\State;
use DockerAutoUpdate\Window;

const DAU_TAG = 'docker-auto-update';
const DAU_UPDATE_SCRIPT = '/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/update_container';
const DAU_NOTIFY_SCRIPT = '/usr/local/emhttp/webGui/scripts/notify';
const DAU_NEXT = '/var/run/docker-auto-update/next';
// how long a container that was healthy before an update may take to be healthy again, and how
// often to look (the environment variables are for the tests)
define('DAU_HEALTH_TIMEOUT', (float) (getenv('DAU_HEALTH_TIMEOUT') ?: 300));
define('DAU_HEALTH_POLL', (float) (getenv('DAU_HEALTH_POLL') ?: 5));

if (!dau_ready()) {
    exit(0);
}

// load Unraid's Docker code the way its own update_container script does (must stay at file scope:
// DockerClient.php relies on globals). Those files also set and unset globals of their own
// (Translations.php unsets $store, $root, $text, …), so nothing of ours lives in a global: the
// checks before this point and the pass after it run inside functions.
$docroot = '/usr/local/emhttp';
require_once "$docroot/webGui/include/Wrappers.php";
extract(parse_plugin_cfg('dynamix', true));
$_SERVER['REQUEST_URI'] = '';
$login_locale = _var($display, 'locale');
require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";

dau_pass();
exit(0);

/** whether a pass should run now; takes the pass lock, which is held until the script exits */
function dau_ready(): bool
{
    static $lock = null;

    $config = (new Config())->load();
    if (!$config['CONTAINERS'] || !is_file('/var/run/dockerd.pid')) {
        @unlink(DAU_NEXT);
        return false;
    }

    // one pass at a time: a plugin update restarts the daemon, possibly while an update is running
    $lock = fopen('/var/run/docker-auto-update.check.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return false;
    }

    // stay out of the way while the Docker tab is updating containers ([d] keeps pgrep from matching the shell)
    exec("pgrep -f '[d]ynamix.docker.manager/scripts/update_container'", $busy);
    return !$busy;
}

/** one pass over the containers with auto-update switched on */
function dau_pass(): void
{
    $store = new Config();
    $config = $store->load();
    $client = new DockerClient();
    $updater = new DockerUpdate();
    $containers = [];
    foreach ($client->getDockerContainers() as $ct) {
        $containers[$ct['Name']] = $ct;
    }

    $stateStore = new State();
    $state = array_intersect_key($stateStore->load(), array_flip($config['CONTAINERS']));

    foreach ($config['CONTAINERS'] as $name) {
        $entry = $state[$name] ?? [];
        try {
            $entry = dau_check($name, $containers[$name] ?? null, $entry, $config, $store, $client, $updater);
        } catch (Throwable $e) {
            $entry = dau_problem($entry, Decision::ERROR, "$name: check failed: " . $e->getMessage());
        }
        if (($entry['result'] ?? null) !== Decision::WAITING) {
            unset($entry['opens']);
        }
        $entry['checked'] = time();
        $state[$name] = $entry;
        $stateStore->save($state);
    }

    // wake the loop when the first waiting container's window opens
    $opens = array_filter(array_column($state, 'opens'));
    if ($opens) {
        @mkdir(dirname(DAU_NEXT), 0755, true);
        file_put_contents(DAU_NEXT, min($opens) . "\n");
    } else {
        @unlink(DAU_NEXT);
    }
}

/** @return array<string, mixed> the container's new state entry */
function dau_check(string $name, ?array $ct, array $entry, array $config, Config $store, DockerClient $client, DockerUpdate $updater): array
{
    if ($ct === null) {
        return dau_problem($entry, Decision::MISSING, "$name: container not found, skipping");
    }
    if (($ct['Manager'] ?? '') !== 'dockerman') {
        return dau_problem($entry, Decision::UNMANAGED, "$name: not created from an Unraid template, skipping");
    }
    $image = (string) $ct['Image'];
    $pinned = str_contains($image, '@');
    $remote = $pinned ? null : $updater->getRemoteVersionV2($image);
    $local = $pinned ? null : $updater->inspectLocalVersion($image);
    $window = Window::parse(Config::windowFor($config, $name)) ?: null;
    $now = time();
    $result = Decision::evaluate(
        $image,
        $remote,
        $local,
        $ct['ImageId'] ?? null,
        $pinned ? null : $client->getImageID($image),
        $entry['attempt'] ?? null,
        $now,
        Window::contains($window, $now),
    );

    switch ($result) {
        case Decision::CURRENT:
            // keep the Docker tab's "up-to-date" label right, e.g. after someone pulled by hand
            if ($updater->getUpdateStatus($image) !== true) {
                $updater->setUpdateStatus($image, $remote);
            }
            unset($entry['logged']);
            $entry['result'] = $result;
            return $entry;
        case Decision::UPDATE:
            return dau_update($name, $image, (string) $remote, $entry, $config, $store);
        case Decision::WAITING:
            $entry['opens'] = Window::nextStart($window, $now);
            return dau_problem($entry, $result, "$name: a new image is ready; waiting for the update window ("
                . Window::describe(Config::windowFor($config, $name)) . '), next at ' . date('D H:i', $entry['opens']));
        case Decision::PINNED:
            return dau_problem($entry, $result, "$name: $image is pinned to a digest, skipping");
        case Decision::NO_REMOTE:
            return dau_problem($entry, $result, "$name: cannot look up $image in its registry");
        case Decision::NO_LOCAL:
            return dau_problem($entry, $result, "$name: local image $image has no registry digest, skipping");
        case Decision::DONE:
            return dau_problem($entry, $result, "$name: already updated to " . Decision::shortDigest($remote) . ', but the registry and the local image still disagree; waiting for the next image');
        default: // BACKOFF: the failure was logged when it happened
            $entry['result'] = $result;
            return $entry;
    }
}

function dau_update(string $name, string $image, string $remote, array $entry, array $config, Config $store): array
{
    $digest = Decision::shortDigest($remote);
    $before = Hooks::state($name);

    $script = $store->precheck($name);
    $where = Config::options($config, $name)['precheck'];
    if (trim($script) !== '' && $where === 'container' && ($before['status'] ?? '') !== 'running') {
        dau_log("$name: not running, so its pre-update check (inside the container) is skipped");
    } elseif (trim($script) !== '') {
        $check = Hooks::precheck($name, $image, $script, $where);
        $entry['precheck'] = ['code' => $check['code'], 'time' => time()];
        if ($check['code'] !== 0) {
            $fresh = ($entry['logged'] ?? null) !== Decision::BLOCKED;
            $said = dau_one_line($check['output']);
            $entry = dau_problem($entry, Decision::BLOCKED, "$name: update to $digest held back by the pre-update check: "
                . Hooks::describe($check['code']) . ($said !== '' ? ": $said" : ''));
            // "not now" is the check doing its job; a check that cannot run would hold updates back for good
            if ($fresh && Hooks::isBroken($check['code']) && $config['NOTIFY'] !== 'none') {
                dau_notify("$name pre-update check failed", "The pre-update check of $name " . Hooks::describe($check['code'])
                    . ', so the update to ' . $digest . ' waits. See the syslog for details.', 'warning');
            }
            return $entry;
        }
    }

    dau_log("$name: updating to $image ($digest)");
    exec(DAU_UPDATE_SCRIPT . ' ' . escapeshellarg(rawurlencode($name)) . ' 2>&1', $output, $code);
    $ok = $code === 0;
    $entry['attempt'] = ['digest' => $remote, 'ok' => $ok, 'time' => time()];
    $entry['result'] = $ok ? Decision::UPDATED : Decision::FAILED;
    unset($entry['logged']);
    if ($ok) {
        dau_log("$name: updated to $digest");
        // only a container that was healthy before can be blamed on the update
        if (($before['status'] ?? '') === 'running' && ($before['health'] ?? null) === 'healthy') {
            $after = dau_wait_healthy($name);
            if ($after === null) {
                dau_log("$name: healthy again");
            } elseif ($after === 'no health check') {
                dau_log("$name: the new image has no health check any more");
            } else {
                $entry['result'] = Decision::UNHEALTHY;
                dau_log("$name: was healthy before the update, but $after now");
                if ($config['NOTIFY'] !== 'none') {
                    dau_notify("$name unhealthy after update", "$name was healthy before the update to $image ($digest), but $after now.", 'warning');
                }
                return $entry;
            }
        }
        if ($config['NOTIFY'] === 'all') {
            dau_notify("$name updated", "$name now runs $image ($digest).", 'normal');
        }
    } else {
        $retry = intdiv(Decision::RETRY_AFTER, 60);
        dau_log("$name: update failed (exit $code); retrying in $retry minutes or when a newer image appears");
        if ($config['NOTIFY'] !== 'none') {
            dau_notify("$name update failed", "Updating $name to $image ($digest) failed. See the syslog for details.", 'warning');
        }
    }
    return $entry;
}

/**
 * Wait for a recreated container's health check to settle.
 *
 * @return string|null null when healthy, else what is wrong ("is unhealthy", …)
 */
function dau_wait_healthy(string $name): ?string
{
    $deadline = microtime(true) + DAU_HEALTH_TIMEOUT;
    while (true) {
        $state = Hooks::state($name);
        if ($state === null) {
            return 'it is gone';
        }
        if (!in_array($state['status'], ['running', 'restarting', 'created'], true)) {
            return "it is not running ({$state['status']})";
        }
        if ($state['status'] === 'running') {
            if ($state['health'] === 'healthy') {
                return null;
            }
            if ($state['health'] === null) {
                return 'no health check';
            }
            if ($state['health'] === 'unhealthy') {
                return 'it is unhealthy';
            }
        }
        if (microtime(true) >= $deadline) {
            $minutes = round(DAU_HEALTH_TIMEOUT / 60, 1);
            return "it did not become healthy within $minutes minutes ({$state['status']}, " . ($state['health'] ?? 'no health') . ')';
        }
        usleep((int) (DAU_HEALTH_POLL * 1_000_000));
    }
}

/** a command's output as one short syslog line */
function dau_one_line(string $output): string
{
    $line = trim((string) preg_replace('/\s+/', ' ', $output));
    return strlen($line) > 300 ? '…' . substr($line, -300) : $line;
}

/** record a lasting problem and write it to the syslog the first time it appears */
function dau_problem(array $entry, string $result, string $message): array
{
    if (($entry['logged'] ?? null) !== $result) {
        dau_log($message);
        $entry['logged'] = $result;
    }
    $entry['result'] = $result;
    return $entry;
}

function dau_log(string $message): void
{
    exec('logger -t ' . DAU_TAG . ' -- ' . escapeshellarg($message));
}

function dau_notify(string $subject, string $description, string $importance): void
{
    exec(DAU_NOTIFY_SCRIPT
        . ' -e ' . escapeshellarg('Docker Auto Update')
        . ' -s ' . escapeshellarg($subject)
        . ' -d ' . escapeshellarg($description)
        . ' -i ' . escapeshellarg($importance)
        . ' -l /Docker');
}
