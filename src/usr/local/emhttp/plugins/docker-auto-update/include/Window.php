<?php
// SPDX-License-Identifier: GPL-2.0-or-later
//
// Update windows: when the plugin may apply an update. Checking for new images happens at any
// time; only the update itself (which restarts the container) waits for the window.
//
//   ""                     any time
//   "02:00-05:00"          every day from 02:00 to 05:00
//   "Sat,Sun 22:00-02:00"  from Saturday and Sunday 22:00 until 02:00 the next morning
//   "Mon-Fri 01:00-03:00"  day ranges are allowed too
//
// Times are the server's local time. A window whose start is after its end runs past midnight;
// its days are the days it starts on. Kept free of Unraid calls so it can be unit-tested.

namespace DockerAutoUpdate;

final class Window
{
    public const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    /**
     * @return array{days:list<int>, start:int, end:int}|null|false the window (days 1 = Monday …
     *         7 = Sunday, start and end in minutes after midnight), null for any time, false if invalid
     */
    public static function parse(string $spec): array|null|false
    {
        $spec = trim($spec);
        if ($spec === '' || strcasecmp($spec, 'any') === 0) {
            return null;
        }
        if (!preg_match('/^(?:([A-Za-z][A-Za-z,\s-]*?)\s+)?(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', $spec, $m)) {
            return false;
        }
        [$h1, $m1, $h2, $m2] = [(int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5]];
        if ($h1 > 23 || $h2 > 23 || $m1 > 59 || $m2 > 59) {
            return false;
        }
        $start = $h1 * 60 + $m1;
        $end = $h2 * 60 + $m2;
        if ($start === $end) {
            return false;
        }
        $days = $m[1] === '' ? array_keys(self::DAYS) : self::parseDays($m[1]);
        if (!$days) {
            return false;
        }
        return ['days' => $days, 'start' => $start, 'end' => $end];
    }

    /** @return list<int> the days in order, or [] if any part is not a day */
    private static function parseDays(string $text): array
    {
        $days = [];
        foreach (preg_split('/\s*,\s*/', trim($text)) as $part) {
            $range = array_map('trim', explode('-', $part));
            $ends = array_map(fn (string $name) => self::day($name), $range);
            if (count($ends) > 2 || in_array(null, $ends, true)) {
                return [];
            }
            [$from, $to] = [$ends[0], $ends[count($ends) - 1]];
            // a range may wrap past Sunday: Sat-Mon
            for ($d = $from, $i = 0; $i < 7; $d = $d % 7 + 1, $i++) {
                $days[$d] = true;
                if ($d === $to) {
                    break;
                }
            }
        }
        ksort($days);
        return array_keys($days);
    }

    private static function day(string $name): ?int
    {
        $index = array_search(ucfirst(strtolower(substr($name, 0, 3))), self::DAYS, true);
        return $index === false || !preg_match('/^[a-z]{3,9}$/i', $name) ? null : $index;
    }

    /** @return string|null the window written the canonical way, '' for any time, null if invalid */
    public static function normalize(string $spec): ?string
    {
        $window = self::parse($spec);
        if ($window === false) {
            return null;
        }
        return $window === null ? '' : self::format($window);
    }

    /** @param array{days:list<int>, start:int, end:int} $window */
    public static function format(array $window): string
    {
        $time = fn (int $minutes) => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        $times = $time($window['start']) . '-' . $time($window['end']);
        if (count($window['days']) === 7) {
            return $times;
        }
        return implode(',', array_map(fn ($d) => self::DAYS[$d], $window['days'])) . ' ' . $times;
    }

    /** "daily 02:00–05:00", "Sat, Sun 22:00–02:00" or "any time" */
    public static function describe(string $spec): string
    {
        $window = self::parse($spec);
        if ($window === false) {
            return 'invalid window';
        }
        if ($window === null) {
            return 'any time';
        }
        [$days, $times] = str_contains($canonical = self::format($window), ' ')
            ? explode(' ', $canonical, 2)
            : ['daily', $canonical];
        return str_replace(',', ', ', $days) . ' ' . str_replace('-', '–', $times);
    }

    /** @param array{days:list<int>, start:int, end:int}|null $window */
    public static function contains(?array $window, int $time): bool
    {
        if ($window === null) {
            return true;
        }
        $day = (int) date('N', $time);
        $minute = (int) date('G', $time) * 60 + (int) date('i', $time);
        if ($window['start'] < $window['end']) {
            return $minute >= $window['start'] && $minute < $window['end'] && in_array($day, $window['days'], true);
        }
        // past midnight: the evening part belongs to today, the morning part to the day before
        if ($minute >= $window['start']) {
            return in_array($day, $window['days'], true);
        }
        return $minute < $window['end'] && in_array($day === 1 ? 7 : $day - 1, $window['days'], true);
    }

    /**
     * @param array{days:list<int>, start:int, end:int}|null $window
     * @return int when the window next opens: $time itself while it is open
     */
    public static function nextStart(?array $window, int $time): int
    {
        if (self::contains($window, $time)) {
            return $time;
        }
        [$y, $mo, $d] = array_map('intval', explode('-', date('Y-n-j', $time)));
        for ($i = 0; $i <= 7; $i++) {
            // mktime handles month ends and daylight saving changes
            $start = mktime(intdiv($window['start'], 60), $window['start'] % 60, 0, $mo, $d + $i, $y);
            if ($start > $time && in_array((int) date('N', $start), $window['days'], true)) {
                return $start;
            }
        }
        return $time + 86400; // not reached: every window has at least one day
    }
}
