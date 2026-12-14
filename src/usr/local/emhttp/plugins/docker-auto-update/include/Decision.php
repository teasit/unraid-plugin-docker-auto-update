<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// Decides whether a container needs updating. Kept free of Docker and Unraid calls so it can be
// unit-tested; scripts/check.php gathers the inputs.

namespace DockerAutoUpdate;

final class Decision
{
    public const UPDATE = 'update';
    public const CURRENT = 'current';
    public const PINNED = 'pinned';
    public const NO_REMOTE = 'no-remote';
    public const NO_LOCAL = 'no-local';
    public const DONE = 'done';
    public const BACKOFF = 'backoff';
    public const WAITING = 'waiting';

    // results only check.php records
    public const UPDATED = 'updated';
    public const FAILED = 'failed';
    public const MISSING = 'missing';
    public const UNMANAGED = 'unmanaged';
    public const ERROR = 'error';
    public const BLOCKED = 'blocked';
    public const UNHEALTHY = 'unhealthy';

    /** after a failed update, wait this long before trying the same image again */
    public const RETRY_AFTER = 3600;

    public const LABELS = [
        self::UPDATE => 'update pending',
        self::CURRENT => 'up to date',
        self::PINNED => 'skipped: image is pinned to a digest',
        self::NO_REMOTE => 'registry lookup failed',
        self::NO_LOCAL => 'skipped: local image has no registry digest',
        self::DONE => 'updated, but the registry still reports another digest',
        self::BACKOFF => 'last update failed, retrying later',
        self::WAITING => 'update pending, waiting for the update window',
        self::UPDATED => 'updated',
        self::FAILED => 'update failed',
        self::MISSING => 'container not found',
        self::UNMANAGED => 'skipped: not created from an Unraid template',
        self::ERROR => 'check failed, see the syslog',
        self::BLOCKED => 'update pending, held back by the pre-update check',
        self::UNHEALTHY => 'updated, but the container is not healthy',
    ];

    /**
     * @param string      $image          the container's image reference, e.g. ghcr.io/owner/app:latest
     * @param string|null $remote         digest the registry reports for that tag (null: lookup failed)
     * @param string|null $local          registry digest of the local image with that tag
     * @param string|null $containerImage id of the image the container was created from
     * @param string|null $tagImage       id of the local image the tag points to now
     * @param array{digest:string, ok:bool, time:int}|null $attempt the last update this plugin ran
     * @param bool        $inWindow       whether the container's update window is open
     */
    public static function evaluate(
        string $image,
        ?string $remote,
        ?string $local,
        ?string $containerImage,
        ?string $tagImage,
        ?array $attempt,
        int $now,
        bool $inWindow = true,
    ): string {
        if (str_contains($image, '@')) {
            return self::PINNED;
        }
        if ($remote === null || $remote === '') {
            return self::NO_REMOTE;
        }
        if ($local === null || $local === '') {
            return self::NO_LOCAL;
        }
        // a newer image in the registry, or a newer image already pulled but the container not recreated
        $outdated = $remote !== $local
            || ($containerImage !== null && $tagImage !== null && $containerImage !== $tagImage);
        if (!$outdated) {
            return self::CURRENT;
        }
        if ($attempt !== null && ($attempt['digest'] ?? null) === $remote) {
            // never loop on the same image: some registries report a digest that never matches the pull
            if (!empty($attempt['ok'])) {
                return self::DONE;
            }
            if ($now - (int) ($attempt['time'] ?? 0) < self::RETRY_AFTER) {
                return self::BACKOFF;
            }
        }
        // checking happens at any time; only the update (a restart) waits for the window
        return $inWindow ? self::UPDATE : self::WAITING;
    }

    public static function label(string $result): string
    {
        return self::LABELS[$result] ?? $result;
    }

    /** "sha256:0123456789abcdef…" → "0123..cdef", the short form Unraid's own notifications use */
    public static function shortDigest(?string $digest): string
    {
        $hex = str_replace('sha256:', '', (string) $digest);
        return strlen($hex) > 8 ? substr($hex, 0, 4) . '..' . substr($hex, -4) : $hex;
    }
}
