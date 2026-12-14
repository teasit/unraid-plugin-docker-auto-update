<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// What check.php asks a container before and after an update: its pre-update check script and
// its state (running, health). Used by check.php and by the settings page's "Test" button.

namespace DockerAutoUpdate;

final class Hooks
{
    /** seconds a pre-update check may run */
    public const TIMEOUT = 60;
    /** the tail of a check's output that is kept for the syslog and the settings page */
    public const OUTPUT_MAX = 4096;

    /**
     * Run a container's pre-update check: with bash on the Unraid host, or with sh inside the
     * running container (docker exec). The update goes ahead only when it exits 0.
     *
     * @param 'host'|'container' $where
     * @return array{code:int, output:string} code 124: timed out; output: stdout and stderr
     */
    public static function precheck(string $name, string $image, string $script, string $where, int $timeout = self::TIMEOUT): array
    {
        $env = ['DAU_CONTAINER' => $name, 'DAU_IMAGE' => $image];
        $limit = ['timeout', '-k', '5', (string) $timeout];
        if ($where === 'container') {
            $command = [...$limit, 'docker', 'exec', '-e', "DAU_CONTAINER=$name", '-e', "DAU_IMAGE=$image", $name, 'sh', '-c', $script, 'precheck'];
        } else {
            $command = [...$limit, 'bash', '-c', $script, 'precheck'];
        }
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            '/tmp',
            array_merge(getenv(), $env),
        );
        if (!is_resource($process)) {
            return ['code' => 127, 'output' => 'cannot start the check'];
        }
        $output = '';
        while (!feof($pipes[1])) {
            $output = substr($output . (string) fread($pipes[1], 8192), -self::OUTPUT_MAX);
        }
        fclose($pipes[1]);
        return ['code' => proc_close($process), 'output' => rtrim($output)];
    }

    /** a human reading of a check's exit code */
    public static function describe(int $code): string
    {
        return match ($code) {
            0 => 'go ahead (exit 0)',
            124 => 'timed out after ' . self::TIMEOUT . ' seconds',
            126, 127 => "could not run (exit $code)",
            default => "not now (exit $code)",
        };
    }

    /** exit codes that mean the check itself is broken, not that it said "not now" */
    public static function isBroken(int $code): bool
    {
        return in_array($code, [124, 125, 126, 127], true);
    }

    /**
     * @return array{status:string, health:?string}|null the container's state ("running",
     *         "exited", "restarting", …) and health ("healthy", "unhealthy", "starting", or null
     *         without a health check); null if Docker doesn't know the container
     */
    public static function state(string $name): ?array
    {
        exec('docker inspect --format ' . escapeshellarg('{{json .State}}') . ' ' . escapeshellarg($name) . ' 2>/dev/null', $out, $code);
        $state = $code === 0 ? json_decode(implode("\n", $out), true) : null;
        if (!is_array($state)) {
            return null;
        }
        $health = $state['Health']['Status'] ?? null;
        return [
            'status' => (string) ($state['Status'] ?? (!empty($state['Running']) ? 'running' : 'exited')),
            'health' => is_string($health) && $health !== '' ? $health : null,
        ];
    }
}
