<?php

declare(strict_types=1);

namespace Factorio;

/** What one mod says about another: "? name >= 1.2.0". */
final class Needs
{
    /** @return array{kind: string, name: string, op: string|null, version: string|null}|null kind: need, optional, against */
    public static function read(string $text): ?array
    {
        if (preg_match('/^\s*(\(\?\)|[!?~+])?\s*(.{1,100}?)(?:\s*(<=|>=|=|<|>)\s*(\d{1,5}\.\d{1,5}(?:\.\d{1,5})?))?\s*$/Du', $text, $part) !== 1 || preg_match(Mods::NAME, $part[2]) !== 1) {
            return null;
        }
        // "~" only changes the order of loading, "+" is a recommendation of the maker.
        $kind = match ($part[1]) {
            '!' => 'against', '?', '(?)', '+' => 'optional', default => 'need'
        };

        return ['kind' => $kind, 'name' => $part[2], 'op' => $part[3] ?? null, 'version' => $part[4] ?? null];
    }

    /** @param list<mixed> $texts @return list<array{kind: string, name: string, op: string|null, version: string|null}> */
    public static function all(array $texts): array
    {
        return array_values(array_filter(array_map(fn (mixed $text): ?array => is_string($text) ? self::read($text) : null, array_slice($texts, 0, 300))));
    }

    /** @param array{op: string|null, version: string|null} $need */
    public static function met(array $need, string $version): bool
    {
        return $need['op'] === null || $need['version'] === null || version_compare(self::three($version), self::three($need['version']), $need['op'] === '=' ? '==' : $need['op']);
    }

    /** "2.0" and "2.0.0" are the same version of a mod. */
    private static function three(string $version): string
    {
        return implode('.', array_map(intval(...), array_pad(explode('.', $version), 3, '0')));
    }
}
