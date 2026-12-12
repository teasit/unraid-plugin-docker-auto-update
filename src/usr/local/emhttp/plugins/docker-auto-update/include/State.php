<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// What the last checks found, per container. Lives in RAM (/var/local), so it starts empty after a
// reboot; that only means one fresh check.
//
//   checked  time of the last check
//   result   a Decision constant
//   attempt  the last update this plugin ran: digest, ok, time
//   logged   the last problem written to the syslog, so a lasting problem is logged once

namespace DockerAutoUpdate;

final class State
{
    public function __construct(private string $file = '/var/local/docker-auto-update/state.json')
    {
    }

    /** @return array<string, array<string, mixed>> */
    public function load(): array
    {
        $data = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        return is_array($data) ? $data : [];
    }

    /** @param array<string, array<string, mixed>> $data */
    public function save(array $data): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $this->file . '.new';
        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false) {
            @rename($tmp, $this->file);
        }
    }
}
