<?php

declare(strict_types=1);

namespace Factorio;

/**
 * The values the game begins with. It brings them as examples beside its files, but the official egg renames those when it installs the server, and
 * from then on they are the person's own. So the examples of the versions this was tried with are kept here, without their explanations.
 */
final class Plain
{
    private const array FILES = ['gen' => 'data/map-gen-settings.example.json', 'map' => 'data/map-settings.example.json', 'server' => 'data/server-settings.example.json'];

    /** @return array<string, mixed> of "gen", "map" or "server" */
    public static function of(string $part, ServerFiles $files): array
    {
        $own = json_decode((string) $files->text(self::FILES[$part], 200_000), true, 32);
        if (is_array($own)) {
            return self::clean($own);
        }
        $all = json_decode((string) file_get_contents(dirname(__DIR__).'/resources/plain.json'), true, 32, JSON_THROW_ON_ERROR);
        $line = Program::line(Program::version($files)) ?? '99.0';

        // The newest one that is not newer than the game; a game older than all of them has those of the oldest.
        return (array_find(array_reverse($all), fn (array $one, string $of): bool => version_compare($of, $line, '<=')) ?? reset($all))[$part];
    }

    /** Without the explanations, which stand in the same file. */
    public static function clean(array $all): array
    {
        $clean = [];
        foreach ($all as $key => $value) {
            str_starts_with((string) $key, '_') || $clean[$key] = is_array($value) && ! array_is_list($value) ? self::clean($value) : $value;
        }

        return $clean;
    }
}
