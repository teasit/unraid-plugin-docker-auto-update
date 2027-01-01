<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// Plugin settings: default.cfg in the plugin folder, overridden by the copy on the flash drive.
//   INTERVAL    minutes between checks (one of Config::INTERVALS)
//   NOTIFY      all | failures | none
//   WINDOW      when updates may be applied (see Window), empty for any time
//   TAB_VIEW    all | advanced: the Docker tab views that show the auto-update checkbox
//
// followed by one section per container that has auto-update switched on or its own settings:
//   [container:NAME]
//   enabled     1 | 0
//   window      empty: the global WINDOW; "any": any time; else this container's own window
//   precheck    host | container: where its pre-update check script runs
//
// The pre-update check scripts are separate files, precheck/NAME.sh next to the settings file:
// multi-line shell scripts don't survive an ini file. Settings from 0.1 (CONTAINERS="a,b") are
// still read, and written the new way on the next save.

namespace DockerAutoUpdate;

require_once __DIR__ . '/Window.php';

final class Config
{
    public const PLUGIN = 'docker-auto-update';
    public const INTERVALS = [1, 5, 15, 30, 60];
    public const NOTIFY = ['all', 'failures', 'none'];
    public const TAB_VIEW = ['all', 'advanced'];
    public const PRECHECK = ['host', 'container'];
    /** the largest pre-update check script the settings page accepts, in bytes */
    public const PRECHECK_MAX = 65536;
    private const SECTION = 'container:';

    public function __construct(
        private string $defaultFile = '/usr/local/emhttp/plugins/docker-auto-update/default.cfg',
        private string $userFile = '/boot/config/plugins/docker-auto-update/docker-auto-update.cfg',
        private string $lockFile = '/var/run/docker-auto-update.cfg.lock',
        private string $precheckDir = '/boot/config/plugins/docker-auto-update/precheck',
    ) {
    }

    /**
     * @return array{INTERVAL:int, NOTIFY:string, WINDOW:string, TAB_VIEW:string, CONTAINERS:list<string>,
     *               OPTIONS:array<string, array{window:string, precheck:string}>}
     */
    public function load(): array
    {
        $defaults = is_file($this->defaultFile) ? (array) @parse_ini_file($this->defaultFile, true) : [];
        $user = is_file($this->userFile) ? (array) @parse_ini_file($this->userFile, true) : [];
        return self::normalize(self::fromIni(array_replace($defaults, $user)));
    }

    /**
     * Read, change and save the settings while holding a lock, so two quick clicks on the
     * Docker tab cannot overwrite each other.
     *
     * @param callable(array):array $change gets the current settings and returns the new ones
     */
    public function update(callable $change): array
    {
        $lock = fopen($this->lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('cannot lock the settings');
        }
        try {
            $config = self::normalize($change($this->load()));
            $this->write($config);
            return $config;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** the ini file's sections and the 0.1 CONTAINERS list → the shape normalize() expects */
    public static function fromIni(array $ini): array
    {
        $config = ['CONTAINERS' => [], 'OPTIONS' => []];
        foreach ($ini as $key => $value) {
            if (is_array($value)) {
                if (!str_starts_with((string) $key, self::SECTION)) {
                    continue;
                }
                $name = substr((string) $key, strlen(self::SECTION));
                if (($value['enabled'] ?? '') === '1') {
                    $config['CONTAINERS'][] = $name;
                }
                $config['OPTIONS'][$name] = [
                    'window' => (string) ($value['window'] ?? ''),
                    'precheck' => (string) ($value['precheck'] ?? ''),
                ];
            } elseif ($key === 'CONTAINERS') {
                array_unshift($config['CONTAINERS'], ...explode(',', (string) $value));
            } else {
                $config[$key] = $value;
            }
        }
        return $config;
    }

    /**
     * @return array{INTERVAL:int, NOTIFY:string, WINDOW:string, TAB_VIEW:string, CONTAINERS:list<string>,
     *               OPTIONS:array<string, array{window:string, precheck:string}>}
     */
    public static function normalize(array $config): array
    {
        $interval = (int) ($config['INTERVAL'] ?? 1);
        $notify = (string) ($config['NOTIFY'] ?? 'all');
        $view = (string) ($config['TAB_VIEW'] ?? 'all');
        $containers = $config['CONTAINERS'] ?? [];
        $options = [];
        foreach ((array) ($config['OPTIONS'] ?? []) as $name => $option) {
            $name = (string) $name;
            if (!self::isValidName($name) || !is_array($option)) {
                continue;
            }
            $option = [
                'window' => self::normalizeContainerWindow((string) ($option['window'] ?? '')),
                'precheck' => in_array($option['precheck'] ?? '', self::PRECHECK, true) ? $option['precheck'] : 'host',
            ];
            // only what differs from the defaults
            if ($option !== ['window' => '', 'precheck' => 'host']) {
                $options[$name] = $option;
            }
        }
        return [
            'INTERVAL' => in_array($interval, self::INTERVALS, true) ? $interval : 1,
            'NOTIFY' => in_array($notify, self::NOTIFY, true) ? $notify : 'all',
            'WINDOW' => Window::normalize((string) ($config['WINDOW'] ?? '')) ?? '',
            'TAB_VIEW' => in_array($view, self::TAB_VIEW, true) ? $view : 'all',
            'CONTAINERS' => self::parseContainers(is_array($containers) ? $containers : explode(',', (string) $containers)),
            'OPTIONS' => $options,
        ];
    }

    /** a container's window setting: '' (use the global one), 'any', or a window */
    public static function normalizeContainerWindow(string $window): string
    {
        if (strcasecmp(trim($window), 'any') === 0) {
            return 'any';
        }
        return Window::normalize($window) ?? '';
    }

    /** @return array{window:string, precheck:string} a container's settings, defaults filled in */
    public static function options(array $config, string $name): array
    {
        return ($config['OPTIONS'][$name] ?? []) + ['window' => '', 'precheck' => 'host'];
    }

    /** the window that applies to a container: its own, or else the global one */
    public static function windowFor(array $config, string $name): string
    {
        $own = self::options($config, $name)['window'];
        return $own === '' ? $config['WINDOW'] : $own;
    }

    /**
     * @param iterable<mixed> $names
     * @return list<string> valid, unique container names in their original order
     */
    public static function parseContainers(iterable $names): array
    {
        $valid = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if (self::isValidName($name) && !in_array($name, $valid, true)) {
                $valid[] = $name;
            }
        }
        return $valid;
    }

    /** Docker's own rule for container names; it also keeps commas, quotes and brackets out of the file. */
    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $name);
    }

    public static function serialize(array $config): string
    {
        $out = sprintf(
            "INTERVAL=\"%d\"\nNOTIFY=\"%s\"\nWINDOW=\"%s\"\nTAB_VIEW=\"%s\"\n",
            $config['INTERVAL'],
            $config['NOTIFY'],
            $config['WINDOW'],
            $config['TAB_VIEW'],
        );
        $names = array_unique(array_merge($config['CONTAINERS'], array_keys($config['OPTIONS'])));
        foreach ($names as $name) {
            $option = self::options($config, $name);
            $out .= sprintf("\n[%s%s]\nenabled=\"%d\"\n", self::SECTION, $name, in_array($name, $config['CONTAINERS'], true));
            if ($option['window'] !== '') {
                $out .= "window=\"{$option['window']}\"\n";
            }
            if ($option['precheck'] !== 'host') {
                $out .= "precheck=\"{$option['precheck']}\"\n";
            }
        }
        return $out;
    }

    public function precheckFile(string $name): string
    {
        return "{$this->precheckDir}/$name.sh";
    }

    /** a container's pre-update check script, '' if it has none */
    public function precheck(string $name): string
    {
        $file = $this->precheckFile($name);
        return self::isValidName($name) && is_file($file) ? (string) @file_get_contents($file) : '';
    }

    /** save a container's pre-update check script; an empty one removes the file */
    public function savePrecheck(string $name, string $script): void
    {
        if (!self::isValidName($name)) {
            throw new \InvalidArgumentException('invalid container name');
        }
        $script = str_replace("\r\n", "\n", $script);
        $file = $this->precheckFile($name);
        if (trim($script) === '') {
            if (is_file($file) && !unlink($file)) {
                throw new \RuntimeException("cannot remove $file");
            }
            return;
        }
        if (!str_ends_with($script, "\n")) {
            $script .= "\n";
        }
        self::atomicWrite($file, $script);
    }

    private function write(array $config): void
    {
        self::atomicWrite($this->userFile, self::serialize($config));
    }

    /** write next to the target and rename, so a power cut never leaves half a file */
    private static function atomicWrite(string $file, string $content): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create $dir");
        }
        $tmp = $file . '.new';
        if (file_put_contents($tmp, $content) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("cannot write $file");
        }
    }
}
