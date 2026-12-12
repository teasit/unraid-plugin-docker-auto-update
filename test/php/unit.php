<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// Unit tests for the parts that need no Unraid: php test/php/unit.php

declare(strict_types=1);

$include = __DIR__ . '/../../src/usr/local/emhttp/plugins/docker-auto-update/include';
require "$include/Config.php";
require "$include/Decision.php";
require "$include/State.php";

use DockerAutoUpdate\Config;
use DockerAutoUpdate\Decision;
use DockerAutoUpdate\State;

$failed = 0;
$passed = 0;
function same(string $what, mixed $expected, mixed $actual): void
{
    global $failed, $passed;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL $what\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}

$tmp = sys_get_temp_dir() . '/dau-unit-' . getmypid();
mkdir($tmp);
register_shutdown_function(fn () => exec('rm -rf ' . escapeshellarg($tmp)));

// --- Config ---------------------------------------------------------------------------------

same('parseContainers keeps valid unique names in order',
    ['web', 'db', 'my.app-1', 'a_b'],
    Config::parseContainers(explode(',', 'web, db,,web, bad name,-dash,my.app-1,a_b,"quoted"')));
same('isValidName rejects a comma', false, Config::isValidName('a,b'));
same('isValidName rejects an empty name', false, Config::isValidName(''));
same('normalize falls back on bad values',
    ['INTERVAL' => 1, 'NOTIFY' => 'all', 'CONTAINERS' => ['x']],
    Config::normalize(['INTERVAL' => '7', 'NOTIFY' => 'loud', 'CONTAINERS' => 'x']));
same('normalize keeps good values',
    ['INTERVAL' => 15, 'NOTIFY' => 'none', 'CONTAINERS' => ['a', 'b']],
    Config::normalize(['INTERVAL' => '15', 'NOTIFY' => 'none', 'CONTAINERS' => ['a', 'b']]));
same('serialize writes Unraid-style ini',
    "INTERVAL=\"5\"\nNOTIFY=\"failures\"\nCONTAINERS=\"a,b\"\n",
    Config::serialize(['INTERVAL' => 5, 'NOTIFY' => 'failures', 'CONTAINERS' => ['a', 'b']]));

$defaultFile = "$tmp/default.cfg";
copy(__DIR__ . '/../../src/usr/local/emhttp/plugins/docker-auto-update/default.cfg', $defaultFile);
$userFile = "$tmp/flash/docker-auto-update/docker-auto-update.cfg";
$config = new Config($defaultFile, $userFile, "$tmp/cfg.lock");
same('load without a user file gives the defaults',
    ['INTERVAL' => 1, 'NOTIFY' => 'all', 'CONTAINERS' => []], $config->load());
$saved = $config->update(function (array $c): array {
    $c['CONTAINERS'][] = 'partyslop';
    $c['INTERVAL'] = 5;
    return $c;
});
same('update returns what it saved', ['INTERVAL' => 5, 'NOTIFY' => 'all', 'CONTAINERS' => ['partyslop']], $saved);
same('update creates the folder and the file', true, is_file($userFile));
same('load reads the saved file back', $saved, $config->load());
same('no temporary file is left behind', false, is_file("$userFile.new"));
file_put_contents($userFile, "NOTIFY=\"none\"\n");
same('user file overrides only what it sets',
    ['INTERVAL' => 1, 'NOTIFY' => 'none', 'CONTAINERS' => []], $config->load());

// --- Decision -------------------------------------------------------------------------------

$img = 'ghcr.io/teasit/partyslop:latest';
$now = 1_800_000_000;
$eval = fn (?string $remote, ?string $local, ?string $ct = 'aaa', ?string $tag = 'aaa', ?array $attempt = null, string $image = 'ghcr.io/teasit/partyslop:latest')
    => Decision::evaluate($image, $remote, $local, $ct, $tag, $attempt, $now);

same('digest-pinned image is skipped', Decision::PINNED, $eval('sha256:1', 'sha256:2', image: 'nginx@sha256:abc'));
same('failed registry lookup', Decision::NO_REMOTE, $eval(null, 'sha256:1'));
same('empty registry digest', Decision::NO_REMOTE, $eval('', 'sha256:1'));
same('no local digest', Decision::NO_LOCAL, $eval('sha256:1', null));
same('same digest and image', Decision::CURRENT, $eval('sha256:1', 'sha256:1'));
same('newer image in the registry', Decision::UPDATE, $eval('sha256:2', 'sha256:1'));
same('newer image pulled but container not recreated', Decision::UPDATE, $eval('sha256:1', 'sha256:1', 'aaa', 'bbb'));
same('unknown image ids fall back to digests', Decision::CURRENT, $eval('sha256:1', 'sha256:1', null, 'bbb'));
same('already updated to this digest: no loop', Decision::DONE,
    $eval('sha256:2', 'sha256:1', attempt: ['digest' => 'sha256:2', 'ok' => true, 'time' => $now - 60]));
same('recent failure for this digest: wait', Decision::BACKOFF,
    $eval('sha256:2', 'sha256:1', attempt: ['digest' => 'sha256:2', 'ok' => false, 'time' => $now - 60]));
same('old failure for this digest: retry', Decision::UPDATE,
    $eval('sha256:2', 'sha256:1', attempt: ['digest' => 'sha256:2', 'ok' => false, 'time' => $now - Decision::RETRY_AFTER]));
same('a newer digest than the failed one: update right away', Decision::UPDATE,
    $eval('sha256:3', 'sha256:1', attempt: ['digest' => 'sha256:2', 'ok' => false, 'time' => $now - 60]));
same('a newer digest than the last update', Decision::UPDATE,
    $eval('sha256:3', 'sha256:2', attempt: ['digest' => 'sha256:2', 'ok' => true, 'time' => $now - 60]));
same('shortDigest', '0123..cdef', Decision::shortDigest('sha256:0123456789abcdef'));
same('shortDigest of nothing', '', Decision::shortDigest(null));
same('every result has a label', [], array_values(array_filter(
    [Decision::UPDATE, Decision::CURRENT, Decision::PINNED, Decision::NO_REMOTE, Decision::NO_LOCAL, Decision::DONE,
        Decision::BACKOFF, Decision::UPDATED, Decision::FAILED, Decision::MISSING, Decision::UNMANAGED, Decision::ERROR],
    fn ($r) => !array_key_exists($r, Decision::LABELS))));

// --- State ----------------------------------------------------------------------------------

$state = new State("$tmp/var/state.json");
same('missing state file is empty', [], $state->load());
$state->save(['web' => ['result' => 'current', 'checked' => 1]]);
same('state round trip', ['web' => ['result' => 'current', 'checked' => 1]], $state->load());
file_put_contents("$tmp/var/state.json", '{broken');
same('broken state file is empty', [], $state->load());

echo "unit: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
