<?php

declare(strict_types=1);

namespace Factorio;

/**
 * Which files a wish needs: the mod itself and everything it cannot be without, each in a version that fits the game and all the others. The portal is
 * asked about each mod by itself, because its lists leave out what a mod needs.
 */
final class Solve
{
    private const int MOST = 200;

    /**
     * @param  array<string, string|null>  $wishes  name => exactly this version, or null for the newest that fits
     * @param  array<string, string>  $have  what is there and stays, name => version
     * @param  array<string, string>  $own  what the game brings itself
     * @return array<string, array{version: string, sha1: string, from: string, title: string}> what has to be fetched
     */
    public static function find(array $wishes, array $have, array $own, ?string $line): array
    {
        $pick = [];
        $rules = [];
        $known = [];
        $open = array_map(strval(...), array_keys($wishes));
        for ($turn = 0; $open !== []; $turn++) {
            throw_if($turn > 2000 || count($pick) > self::MOST, new Refused('too_many_mods', 422));
            $name = array_shift($open);
            $mod = $known[$name] ??= Portal::mod($name) ?? throw new Refused('not_in_portal', 404, ['name' => $name]);
            $want = $wishes[$name] ?? null;
            $release = array_find($mod['releases'], fn (array $one): bool => ($line === null || $one['line'] === $line) && ($want === null || $one['version'] === $want) && self::fits($one['version'], $rules[$name] ?? []) && self::plays($one, $own));
            throw_if($release === null, new Refused($want === null ? 'none_fits' : 'not_this_version', 409, ['name' => $mod['title'], 'version' => $want ?? (string) $line]));
            if (($pick[$name]['version'] ?? null) === $release['version']) {
                continue;
            }
            $pick[$name] = ['version' => $release['version'], 'sha1' => $release['sha1'], 'from' => $release['from'], 'title' => $mod['title'], 'needs' => $release['needs']];
            foreach (Needs::all($release['needs']) as $need) {
                if ($need['kind'] !== 'need' || in_array($need['name'], Program::OWN, true)) {
                    continue;
                }
                $rules[$need['name']][] = $need;
                $there = $pick[$need['name']]['version'] ?? $have[$need['name']] ?? null;
                if ($there === null || ! Needs::met($need, $there)) {
                    $open[] = $need['name'];
                }
            }
        }
        // What was chosen first may stand against what came later.
        $all = array_map(fn (array $one): string => $one['version'], $pick) + $have;
        foreach ($pick as $name => $one) {
            foreach (Needs::all($one['needs']) as $need) {
                throw_if($need['kind'] === 'against' && isset($all[$need['name']]) && Needs::met($need, $all[$need['name']]), new Refused('against', 409, ['name' => $one['title'], 'other' => $need['name']]));
                throw_if($need['kind'] === 'need' && isset($all[$need['name']]) && ! Needs::met($need, $all[$need['name']]), new Refused('none_fits', 409, ['name' => $need['name'], 'version' => (string) $line]));
            }
        }

        return array_map(fn (array $one): array => array_diff_key($one, ['needs' => 1]), $pick);
    }

    /** @param list<array{op: string|null, version: string|null}> $rules */
    private static function fits(string $version, array $rules): bool
    {
        return array_all($rules, fn (array $need): bool => Needs::met($need, $version));
    }

    /** Whether this server has the parts of the game it asks for, in a version that is new enough. */
    private static function plays(array $release, array $own): bool
    {
        return array_all(Needs::all($release['needs']), fn (array $need): bool => $need['kind'] !== 'need' || ! in_array($need['name'], Program::OWN, true) || isset($own[$need['name']]) && Needs::met($need, $own[$need['name']]));
    }
}
