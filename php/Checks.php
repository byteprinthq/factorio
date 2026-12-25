<?php

declare(strict_types=1);

namespace Factorio;

/** What is wrong with a server or will soon be, each with the page where it is put right. */
final class Checks
{
    /**
     * @param  array{version: string, mods: list<array{name: string, version: string}>|null}|null  $save  what the save says about itself
     * @param  list<string>  $shown  the console
     * @return list<array{id: string, bad: bool, part: string|null, about: array<string, string|int>}>
     */
    public static function find(Place $place, ServerFiles $files, string $state, ?array $save, ?string $version, array $shown): array
    {
        $all = [];
        $add = function (string $id, bool $bad, ?string $part, array $about = []) use (&$all): void {
            $all[] = ['id' => $id, 'bad' => $bad, 'part' => $part, 'about' => $about];
        };
        $version === null && $add('no_program', true, null);
        $path = $place->save();
        if ($path === null) {
            $add('save_none', false, null);
        } else {
            $name = substr(basename($path), 0, -4);
            if ($files->size($path) === null) {
                // The command of the official egg makes a map when there is none; the one of others does not, and the game ends at once.
                $makes = str_contains($place->server->startup, '--create');
                $add($makes ? 'save_new' : 'save_missing', ! $makes, 'saves', ['name' => $name]);
            } elseif ($save === null) {
                $add('save_broken', true, 'saves', ['name' => $name]);
            } elseif (Program::newer($save['version'], $version)) {
                $add('save_newer', true, 'version', ['name' => $name, 'version' => $save['version']]);
            }
        }
        $settings = json_decode((string) $files->text($place->settings()), true, 32);
        if ($files->has($place->settings()) && ! is_array($settings)) {
            $add('settings_broken', true, 'settings');
        }
        $of = fn (string $key): string => (string) ($place->bound->value("set.$key") ?? (is_scalar($settings[$key] ?? null) ? $settings[$key] : ''));
        if (is_array($settings) && (($settings['visibility']['public'] ?? false) === true) && (in_array($of('username'), ['', 'unnamed'], true) || in_array($of('token'), ['', 'undefined'], true) && $of('password') === '')) {
            $add('public_no_key', false, 'settings');
        }
        if ($place->whitelisted() && (new People($files, $place))->read('white') === []) {
            $add('white_empty', false, 'players');
        }
        $mods = (new Mods($files, $place))->all();
        $mods['readable'] || $add('mods_unreadable', true, 'mods');
        foreach ($mods['list'] as $one) {
            if (! $one['on']) {
                continue;
            }
            if (! $one['good']) {
                $add('mod_broken', true, 'mods', ['name' => $one['title']]);
            } elseif (! $one['fits']) {
                $add('mod_other_line', true, 'mods', ['name' => $one['title'], 'line' => (string) $one['line']]);
            } elseif ($one['missing'] !== []) {
                $add('mod_missing', true, 'mods', ['name' => $one['title'], 'other' => implode(', ', $one['missing'])]);
            } elseif ($one['against'] !== []) {
                $add('mod_against', true, 'mods', ['name' => $one['title'], 'other' => implode(', ', $one['against'])]);
            }
        }
        if ($state === 'offline') {
            $reason = self::ended($shown);
            $reason === null || $add('ended', true, null, ['reason' => $reason]);
        }

        return array_slice($all, 0, 12);
    }

    /** Why the last start came to nothing: an error after which no game began. @param list<string> $shown */
    public static function ended(array $shown): ?string
    {
        foreach (array_reverse($shown) as $line) {
            if (str_contains($line, 'to(InGame)')) {
                return null;
            }
            if (preg_match('/^\s*[\d.]+ Error \w+\.cpp:\d+: \S/', $line) === 1) {
                return Job::reason($line);
            }
        }

        return null;
    }
}
