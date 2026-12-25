<?php

declare(strict_types=1);

namespace Factorio;

use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** Whether a server runs Factorio, and where on it things lie. All paths are seen from the root of the server, without a slash in front. */
final class Place
{
    public const string HOME = '/home/container';

    private function __construct(public readonly Server $server, public readonly Bound $bound) {}

    public static function fits(Server $server): bool
    {
        $egg = mb_strtolower($server->egg->name);
        $chosen = array_filter(array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) ((new ExtensionSettings('factorio'))->get('eggs') ?? [])));
        if ($chosen !== []) {
            return in_array($egg, $chosen, true);
        }

        // The program itself with a save to load. Clusterio only looks after servers of its own and is something else.
        return preg_match('#bin/x64/factorio\b.*--start-server#is', $server->startup) === 1;
    }

    public static function of(Server $server): self
    {
        throw_unless(self::fits($server), new Refused('game', 404));

        return new self($server, Bound::of($server));
    }

    /** "saves/world.zip": what is loaded at the next start. Null: the command names none, or takes the newest. */
    public function save(): ?string
    {
        $path = self::path((string) $this->bound->value('save'));

        return $path === null || ! str_ends_with(strtolower($path), '.zip') ? null : $path;
    }

    /** Where new saves go, so that the start command finds them. */
    public function saves(): string
    {
        $save = $this->save();

        return $save === null ? 'saves' : ServerFiles::above($save);
    }

    /** The game itself always writes its own saves into "saves". @return list<string> */
    public function folders(): array
    {
        return array_values(array_unique([$this->saves(), 'saves']));
    }

    public function settings(): string
    {
        return self::path((string) $this->bound->value('settings')) ?? 'data/server-settings.json';
    }

    public function mapGen(): string
    {
        return self::path((string) $this->bound->value('map_gen')) ?? 'data/map-gen-settings.json';
    }

    public function map(): string
    {
        return self::path((string) $this->bound->value('map')) ?? 'data/map-settings.json';
    }

    public function mods(): string
    {
        return self::path((string) $this->bound->value('mods')) ?? 'mods';
    }

    /** admin, ban or white */
    public function list(string $which): string
    {
        return self::path((string) $this->bound->value($which)) ?? "server-{$which}list.json";
    }

    /** The game keeps and asks its whitelist only when it is started with this word; without it a list from the console is gone after a restart. */
    public function whitelisted(): bool
    {
        return preg_match('/\s--use-server-whitelist(?:\s|$)/', $this->server->startup) === 1;
    }

    /** "./bin/x64/factorio", with box64 in front of it on a machine with an ARM processor. */
    public function program(): string
    {
        return preg_match('#((?:\bbox64\s+)?(?:\./|/home/container/)?bin/x64/factorio)\b#', $this->server->startup, $part) === 1 ? $part[1] : './bin/x64/factorio';
    }

    /** From "/home/container/x" or "./x" to "x". Null: empty, or it leads out of the server. The root itself is "". */
    public static function path(string $said): ?string
    {
        $said = trim($said);
        if ($said === '' || preg_match('/[\x00-\x1f\\\\]/', $said) === 1) {
            return null;
        }
        if (str_starts_with($said, '/')) {
            if ($said !== self::HOME && ! str_starts_with($said, self::HOME.'/')) {
                return null;
            }
            $said = substr($said, strlen(self::HOME));
        }
        $parts = array_filter(explode('/', $said), fn (string $part): bool => $part !== '' && $part !== '.');

        return in_array('..', $parts, true) ? null : implode('/', $parts);
    }

    public static function join(string $folder, string $name): string
    {
        return ltrim("$folder/$name", '/');
    }
}
