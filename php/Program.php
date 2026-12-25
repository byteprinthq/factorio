<?php

declare(strict_types=1);

namespace Factorio;

/** Which version lies on the server, read from its own files, and which files belong to the program and not to the person. */
final class Program
{
    public const string ARRIVAL = ServerFiles::OURS.'/new';

    public const string MAIN = 'bin/x64/factorio';

    /** What the game brings itself. With "base" they are switched like mods and need no download. */
    public const array OWN = ['base', 'core', 'elevated-rails', 'quality', 'recycler', 'space-age'];

    public static function version(ServerFiles $files): ?string
    {
        $info = json_decode((string) $files->text('data/base/info.json', 20_000), true);
        $version = is_array($info) ? $info['version'] ?? null : null;

        return is_string($version) && preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/D', $version) === 1 ? $version : null;
    }

    /** "2.1" of "2.1.28": a mod is made for one of these and is refused by all others. */
    public static function line(?string $version): ?string
    {
        return $version === null || preg_match('/^(\d+\.\d+)(?:\.|$)/', $version, $part) !== 1 ? null : $part[1];
    }

    public static function newer(?string $there, ?string $here): bool
    {
        return $there !== null && $here !== null && version_compare($there, $here, '>');
    }
}
