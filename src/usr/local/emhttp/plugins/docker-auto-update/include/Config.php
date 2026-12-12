<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// Plugin settings: default.cfg in the plugin folder, overridden by the copy on the flash drive.
//   INTERVAL    minutes between checks (one of Config::INTERVALS)
//   NOTIFY      all | failures | none
//   CONTAINERS  comma-separated names of the containers to keep up to date

namespace DockerAutoUpdate;

final class Config
{
    public const PLUGIN = 'docker-auto-update';
    public const INTERVALS = [1, 5, 15, 30, 60];
    public const NOTIFY = ['all', 'failures', 'none'];

    public function __construct(
        private string $defaultFile = '/usr/local/emhttp/plugins/docker-auto-update/default.cfg',
        private string $userFile = '/boot/config/plugins/docker-auto-update/docker-auto-update.cfg',
        private string $lockFile = '/var/run/docker-auto-update.cfg.lock',
    ) {
    }

    /** @return array{INTERVAL:int, NOTIFY:string, CONTAINERS:list<string>} */
    public function load(): array
    {
        $defaults = is_file($this->defaultFile) ? (array) @parse_ini_file($this->defaultFile) : [];
        $user = is_file($this->userFile) ? (array) @parse_ini_file($this->userFile) : [];
        return self::normalize(array_replace($defaults, $user));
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

    /** @return array{INTERVAL:int, NOTIFY:string, CONTAINERS:list<string>} */
    public static function normalize(array $config): array
    {
        $interval = (int) ($config['INTERVAL'] ?? 1);
        $notify = (string) ($config['NOTIFY'] ?? 'all');
        $containers = $config['CONTAINERS'] ?? [];
        return [
            'INTERVAL' => in_array($interval, self::INTERVALS, true) ? $interval : 1,
            'NOTIFY' => in_array($notify, self::NOTIFY, true) ? $notify : 'all',
            'CONTAINERS' => self::parseContainers(is_array($containers) ? $containers : explode(',', (string) $containers)),
        ];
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

    /** Docker's own rule for container names; it also keeps commas and quotes out of the file. */
    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $name);
    }

    /** @param array{INTERVAL:int, NOTIFY:string, CONTAINERS:list<string>} $config */
    public static function serialize(array $config): string
    {
        return sprintf(
            "INTERVAL=\"%d\"\nNOTIFY=\"%s\"\nCONTAINERS=\"%s\"\n",
            $config['INTERVAL'],
            $config['NOTIFY'],
            implode(',', $config['CONTAINERS']),
        );
    }

    private function write(array $config): void
    {
        $dir = dirname($this->userFile);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create $dir");
        }
        // write next to the target and rename, so a power cut never leaves half a file
        $tmp = $this->userFile . '.new';
        if (file_put_contents($tmp, self::serialize($config)) === false || !rename($tmp, $this->userFile)) {
            @unlink($tmp);
            throw new \RuntimeException("cannot write {$this->userFile}");
        }
    }
}
