#!/usr/bin/php -q
<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// One pass over the containers that have auto-update switched on: ask the registry for the tag's
// current digest and, when the container is behind, recreate it with Unraid's own update script
// (the same one the Docker tab's "apply update" link runs). Started by scripts/daemon.

require_once __DIR__ . '/../include/Config.php';
require_once __DIR__ . '/../include/Decision.php';
require_once __DIR__ . '/../include/State.php';

use DockerAutoUpdate\Config;
use DockerAutoUpdate\Decision;
use DockerAutoUpdate\State;

const DAU_TAG = 'docker-auto-update';
const DAU_UPDATE_SCRIPT = '/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/update_container';
const DAU_NOTIFY_SCRIPT = '/usr/local/emhttp/webGui/scripts/notify';

$config = (new Config())->load();
if (!$config['CONTAINERS'] || !is_file('/var/run/dockerd.pid')) {
    exit(0);
}

// one pass at a time: a plugin update restarts the daemon, possibly while an update is running
$lock = fopen('/var/run/docker-auto-update.check.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

// stay out of the way while the Docker tab is updating containers ([d] keeps pgrep from matching the shell)
exec("pgrep -f '[d]ynamix.docker.manager/scripts/update_container'", $busy);
if ($busy) {
    exit(0);
}

// load Unraid's Docker code the way its own update_container script does (must stay at file scope:
// DockerClient.php relies on globals)
$docroot = '/usr/local/emhttp';
require_once "$docroot/webGui/include/Wrappers.php";
extract(parse_plugin_cfg('dynamix', true));
$_SERVER['REQUEST_URI'] = '';
$login_locale = _var($display, 'locale');
require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";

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
        $entry = dau_check($name, $containers[$name] ?? null, $entry, $config, $client, $updater);
    } catch (Throwable $e) {
        $entry = dau_problem($entry, Decision::ERROR, "$name: check failed: " . $e->getMessage());
    }
    $entry['checked'] = time();
    $state[$name] = $entry;
    $stateStore->save($state);
}
exit(0);

/** @return array<string, mixed> the container's new state entry */
function dau_check(string $name, ?array $ct, array $entry, array $config, DockerClient $client, DockerUpdate $updater): array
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
    $result = Decision::evaluate(
        $image,
        $remote,
        $local,
        $ct['ImageId'] ?? null,
        $pinned ? null : $client->getImageID($image),
        $entry['attempt'] ?? null,
        time(),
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
            return dau_update($name, $image, (string) $remote, $entry, $config);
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

function dau_update(string $name, string $image, string $remote, array $entry, array $config): array
{
    $digest = Decision::shortDigest($remote);
    dau_log("$name: updating to $image ($digest)");
    exec(DAU_UPDATE_SCRIPT . ' ' . escapeshellarg(rawurlencode($name)) . ' 2>&1', $output, $code);
    $ok = $code === 0;
    $entry['attempt'] = ['digest' => $remote, 'ok' => $ok, 'time' => time()];
    $entry['result'] = $ok ? Decision::UPDATED : Decision::FAILED;
    unset($entry['logged']);
    if ($ok) {
        dau_log("$name: updated to $digest");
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
