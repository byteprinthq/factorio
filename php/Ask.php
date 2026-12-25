<?php

declare(strict_types=1);

namespace Factorio;

/** Questions to the running game and how its answers are read. All of them only look; none of them switches achievements off. */
final class Ask
{
    /** "Online players (2):" and then one name on each line. @return array{count: int, players: list<string>}|null null: this is not the answer yet */
    public static function online(array $lines): ?array
    {
        for ($at = count($lines) - 1; $at >= 0; $at--) {
            if (preg_match('/^Online players \((\d+)\):\s*$/', $lines[$at], $head) !== 1) {
                continue;
            }
            $players = [];
            foreach (array_slice($lines, $at + 1, (int) $head[1]) as $line) {
                if (preg_match('/^\s+(\S.{0,99}?)(?: \(online\))?\s*$/u', $line, $part) === 1) {
                    $players[] = $part[1];
                }
            }

            return count($players) < (int) $head[1] ? null : ['count' => (int) $head[1], 'players' => $players];
        }

        return null;
    }

    /**
     * "[planet=nauvis] Nauvis - Evolution factor: 0.4512. (Time 12%) (Pollution 60%) (Spawner kills 27%)", before 2.0 without the planet.
     *
     * @return list<array{place: string, factor: float, time: int, pollution: int, kills: int}>|null
     */
    public static function evolution(array $lines): ?array
    {
        $all = [];
        foreach ($lines as $line) {
            if (preg_match('/^(?:\[planet=[\w-]+\]\s*)?(?:(.{1,60}?) - )?Evolution factor: ([\d.]+?)\.? \(Time (\d+)%\) \(Pollution (\d+)%\) \(Spawner kills (\d+)%\)/u', trim($line), $part) === 1) {
                $all[] = ['place' => $part[1], 'factor' => (float) $part[2], 'time' => (int) $part[3], 'pollution' => (int) $part[4], 'kills' => (int) $part[5]];
            }
        }

        return $all === [] ? null : $all;
    }

    /** "1 day, 3 hours, 12 minutes and 5 seconds" in seconds. */
    public static function time(array $lines): ?int
    {
        foreach (array_reverse($lines) as $line) {
            $line = trim($line);
            if (preg_match('/^(?:\d+ (?:day|hour|minute|second)s?(?:, | and |, and |$))+$/D', $line) === 1) {
                preg_match_all('/(\d+) (day|hour|minute|second)/', $line, $all, PREG_SET_ORDER);

                return array_sum(array_map(fn (array $one): int => (int) $one[1] * ['day' => 86_400, 'hour' => 3600, 'minute' => 60, 'second' => 1][$one[2]], $all));
            }
        }

        return null;
    }
}
