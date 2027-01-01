<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// Unit tests for the parts that need no Unraid: php test/php/unit.php

declare(strict_types=1);

$include = __DIR__ . '/../../src/usr/local/emhttp/plugins/docker-auto-update/include';
require_once "$include/Config.php";
require_once "$include/Decision.php";
require_once "$include/State.php";
require_once "$include/Window.php";
require_once "$include/Hooks.php";

use DockerAutoUpdate\Config;
use DockerAutoUpdate\Decision;
use DockerAutoUpdate\Hooks;
use DockerAutoUpdate\State;
use DockerAutoUpdate\Window;

date_default_timezone_set('Europe/Berlin'); // has daylight saving time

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
$empty = ['INTERVAL' => 1, 'NOTIFY' => 'all', 'WINDOW' => '', 'TAB_VIEW' => 'all', 'CONTAINERS' => [], 'OPTIONS' => []];
same('normalize falls back on bad values',
    array_replace($empty, ['CONTAINERS' => ['x']]),
    Config::normalize(['INTERVAL' => '7', 'NOTIFY' => 'loud', 'WINDOW' => '25:00-26:00', 'TAB_VIEW' => 'moon', 'CONTAINERS' => 'x']));
same('normalize keeps good values',
    ['INTERVAL' => 15, 'NOTIFY' => 'none', 'WINDOW' => 'Sat,Sun 02:00-05:00', 'TAB_VIEW' => 'advanced', 'CONTAINERS' => ['a', 'b'],
        'OPTIONS' => ['a' => ['window' => 'any', 'precheck' => 'container']]],
    Config::normalize(['INTERVAL' => '15', 'NOTIFY' => 'none', 'WINDOW' => 'sun,sat 2:00-05:00', 'TAB_VIEW' => 'advanced', 'CONTAINERS' => ['a', 'b'],
        'OPTIONS' => ['a' => ['window' => 'ANY', 'precheck' => 'container']]]));
same('normalize drops options that are all defaults, bad names and bad values',
    ['b' => ['window' => '', 'precheck' => 'container'], 'c' => ['window' => '01:00-02:00', 'precheck' => 'host']],
    Config::normalize(['OPTIONS' => [
        'a' => ['window' => '', 'precheck' => 'host'],
        'b' => ['window' => 'nonsense', 'precheck' => 'container'],
        'c' => ['window' => '1:00-2:00', 'precheck' => 'moon'],
        'bad name' => ['window' => 'any'],
    ]])['OPTIONS']);
$full = ['INTERVAL' => 5, 'NOTIFY' => 'failures', 'WINDOW' => '02:00-05:00', 'TAB_VIEW' => 'advanced', 'CONTAINERS' => ['a', 'b'],
    'OPTIONS' => ['b' => ['window' => 'any', 'precheck' => 'host'], 'off' => ['window' => '', 'precheck' => 'container']]];
same('serialize writes the globals and a section per container',
    "INTERVAL=\"5\"\nNOTIFY=\"failures\"\nWINDOW=\"02:00-05:00\"\nTAB_VIEW=\"advanced\"\n"
    . "\n[container:a]\nenabled=\"1\"\n"
    . "\n[container:b]\nenabled=\"1\"\nwindow=\"any\"\n"
    . "\n[container:off]\nenabled=\"0\"\nprecheck=\"container\"\n",
    Config::serialize($full));
same('fromIni reads sections back', $full, Config::normalize(Config::fromIni(parse_ini_string(Config::serialize($full), true))));
same('fromIni reads the 0.1 container list',
    ['a', 'b', 'c'],
    Config::normalize(Config::fromIni(parse_ini_string("CONTAINERS=\"a,b\"\n[container:c]\nenabled=\"1\"\n[container:d]\nenabled=\"0\"\n", true)))['CONTAINERS']);
same('a container named like a global setting stays a container',
    ['INTERVAL' => 5, 'CONTAINERS' => ['INTERVAL']],
    array_intersect_key(Config::normalize(Config::fromIni(parse_ini_string(
        Config::serialize(['CONTAINERS' => ['INTERVAL'], 'INTERVAL' => 5] + $empty), true))), ['INTERVAL' => 0, 'CONTAINERS' => 0]));
same('windowFor: own window', 'any', Config::windowFor($full, 'b'));
same('windowFor: the global window', '02:00-05:00', Config::windowFor($full, 'a'));
same('options fills in the defaults', ['window' => '', 'precheck' => 'host'], Config::options($full, 'nope'));

$defaultFile = "$tmp/default.cfg";
copy(__DIR__ . '/../../src/usr/local/emhttp/plugins/docker-auto-update/default.cfg', $defaultFile);
$userFile = "$tmp/flash/docker-auto-update/docker-auto-update.cfg";
$config = new Config($defaultFile, $userFile, "$tmp/cfg.lock", "$tmp/flash/docker-auto-update/precheck");
same('load without a user file gives the defaults', $empty, $config->load());
$saved = $config->update(function (array $c): array {
    $c['CONTAINERS'][] = 'partyslop';
    $c['INTERVAL'] = 5;
    $c['OPTIONS']['partyslop'] = ['window' => 'Mon 01:00-02:00', 'precheck' => 'host'];
    return $c;
});
same('update returns what it saved',
    array_replace($empty, ['INTERVAL' => 5, 'CONTAINERS' => ['partyslop'], 'OPTIONS' => ['partyslop' => ['window' => 'Mon 01:00-02:00', 'precheck' => 'host']]]),
    $saved);
same('update creates the folder and the file', true, is_file($userFile));
same('load reads the saved file back', $saved, $config->load());
same('no temporary file is left behind', false, is_file("$userFile.new"));
file_put_contents($userFile, "NOTIFY=\"none\"\nCONTAINERS=\"old,style\"\n");
same('user file overrides only what it sets, and 0.1 settings still load',
    array_replace($empty, ['NOTIFY' => 'none', 'CONTAINERS' => ['old', 'style']]), $config->load());

same('no pre-update check', '', $config->precheck('partyslop'));
$config->savePrecheck('partyslop', "#!/bin/bash\r\necho one\r\nexit 1");
same('pre-update check saved with Unix line ends and a final newline', "#!/bin/bash\necho one\nexit 1\n", $config->precheck('partyslop'));
same('pre-update check file', "$tmp/flash/docker-auto-update/precheck/partyslop.sh", $config->precheckFile('partyslop'));
$config->savePrecheck('partyslop', "  \n");
same('an empty pre-update check removes the file', false, is_file($config->precheckFile('partyslop')));
same('a bad name reads no check', '', $config->precheck('../x'));

// --- Window ---------------------------------------------------------------------------------

same('any time', null, Window::parse(''));
same('any', null, Window::parse(' Any '));
same('every day', ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => 120, 'end' => 300], Window::parse('02:00-05:00'));
same('days and a range wrapping past Sunday', ['days' => [1, 3, 6, 7], 'start' => 1320, 'end' => 120], Window::parse('Wed, sat-mon 22:00 - 2:00'));
same('full day names', [1, 5], Window::parse('Monday,Friday 01:00-02:00')['days']);
foreach (['25:00-26:00', '01:00-01:00', 'Mox 01:00-02:00', 'Mon- 01:00-02:00', '01:00', 'Mon,,Tue 01:00-02:00', '1:60-2:00'] as $bad) {
    same("invalid window $bad", false, Window::parse($bad));
}
same('normalize', 'Mon,Wed 02:00-05:30', Window::normalize('wed,MON 2:00-5:30'));
same('normalize all days', '02:00-05:00', Window::normalize('Mon-Sun 02:00-05:00'));
same('normalize any', '', Window::normalize('any'));
same('normalize invalid', null, Window::normalize('soon'));
same('describe', 'Sat, Sun 22:00–02:00', Window::describe('Sat,Sun 22:00-02:00'));
same('describe daily', 'daily 02:00–05:00', Window::describe('02:00-05:00'));
same('describe any', 'any time', Window::describe(''));

$at = fn (string $when) => (int) strtotime("$when Europe/Berlin");
$night = Window::parse('Sat 22:00-02:00'); // 2026-12-19 is a Saturday
same('before the window', false, Window::contains($night, $at('2026-12-19 21:59')));
same('in the evening part', true, Window::contains($night, $at('2026-12-19 22:00')));
same('in the morning part, the next day', true, Window::contains($night, $at('2026-12-20 01:59')));
same('the end is outside', false, Window::contains($night, $at('2026-12-20 02:00')));
same('the morning part of the window day is not in it', false, Window::contains($night, $at('2026-12-19 01:00')));
same('the evening of another day is not in it', false, Window::contains($night, $at('2026-12-20 22:30')));
same('any time contains everything', true, Window::contains(null, $at('2026-12-19 12:00')));
same('Sunday window crossing into Monday', true, Window::contains(Window::parse('Sun 23:00-01:00'), $at('2026-12-21 00:30')));
same('next start later today', $at('2026-12-19 22:00'), Window::nextStart($night, $at('2026-12-19 12:00')));
same('next start a week later', $at('2026-12-26 22:00'), Window::nextStart($night, $at('2026-12-20 02:00')));
same('next start while open is now', $at('2026-12-19 23:00'), Window::nextStart($night, $at('2026-12-19 23:00')));
same('next start across a month end', $at('2027-01-01 03:00'), Window::nextStart(Window::parse('03:00-04:00'), $at('2026-12-31 05:00')));
// 2027-03-28: clocks go from 02:00 to 03:00 in Berlin; the day after is a normal day again
same('next start keeps local time across daylight saving', $at('2027-03-29 01:30'),
    Window::nextStart(Window::parse('Mon 01:30-02:30'), $at('2027-03-28 12:00')));

// --- Hooks ----------------------------------------------------------------------------------

same('a check that exits 0', ['code' => 0, 'output' => "hello web\nimage x:1"],
    Hooks::precheck('web', 'x:1', "echo hello \$DAU_CONTAINER\necho image \"\$DAU_IMAGE\" >&2", 'host'));
same('a check that says not now', 3, Hooks::precheck('web', 'x:1', "if true; then\n  exit 3\nfi", 'host')['code']);
same('a check that takes too long', 124, Hooks::precheck('web', 'x:1', 'sleep 5', 'host', 1)['code']);
same('the output is cut to its tail', Hooks::OUTPUT_MAX, strlen(Hooks::precheck('web', 'x', 'head -c 100000 /dev/zero | tr "\0" a', 'host')['output']));
same('describe exit codes', ['go ahead (exit 0)', 'not now (exit 1)', 'timed out after 60 seconds', 'could not run (exit 127)'],
    array_map([Hooks::class, 'describe'], [0, 1, 124, 127]));
same('broken checks', [false, false, true, true], array_map([Hooks::class, 'isBroken'], [0, 1, 124, 126]));

// --- Decision -------------------------------------------------------------------------------

$img = 'ghcr.io/teasit/partyslop:latest';
$now = 1_800_000_000;
$eval = fn (?string $remote, ?string $local, ?string $ct = 'aaa', ?string $tag = 'aaa', ?array $attempt = null, string $image = 'ghcr.io/teasit/partyslop:latest', bool $inWindow = true)
    => Decision::evaluate($image, $remote, $local, $ct, $tag, $attempt, $now, $inWindow);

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
same('outside the window: wait', Decision::WAITING, $eval('sha256:2', 'sha256:1', inWindow: false));
same('outside the window, pulled but not recreated: wait', Decision::WAITING, $eval('sha256:1', 'sha256:1', 'aaa', 'bbb', inWindow: false));
same('outside the window and current: current', Decision::CURRENT, $eval('sha256:1', 'sha256:1', inWindow: false));
same('outside the window after a recent failure: back off', Decision::BACKOFF,
    $eval('sha256:2', 'sha256:1', attempt: ['digest' => 'sha256:2', 'ok' => false, 'time' => $now - 60], inWindow: false));
same('shortDigest', '0123..cdef', Decision::shortDigest('sha256:0123456789abcdef'));
same('shortDigest of nothing', '', Decision::shortDigest(null));
same('every result has a label', [], array_values(array_filter(
    [Decision::UPDATE, Decision::CURRENT, Decision::PINNED, Decision::NO_REMOTE, Decision::NO_LOCAL, Decision::DONE,
        Decision::BACKOFF, Decision::UPDATED, Decision::FAILED, Decision::MISSING, Decision::UNMANAGED, Decision::ERROR,
        Decision::WAITING, Decision::BLOCKED, Decision::UNHEALTHY],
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
