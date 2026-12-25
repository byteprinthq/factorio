<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Support\Facades\Cache;

/**
 * The saves of a server and the copies this extension keeps of them. A save is one archive, named here by its path without ".zip". Nothing is ever
 * written over or thrown away: what goes, goes into a copy first.
 */
final class Saves
{
    public const string COPIES = ServerFiles::OURS.'/saves';

    /** Where the browser puts a file before it was looked at. */
    public const string ARRIVALS = ServerFiles::OURS.'/arrivals';

    /** So many seconds saves are read to say what is in them; the rest is shown with name and size, and read when the page is opened again. */
    private const int LOOK = 6;

    /** What the variable of the official egg takes too. */
    public const string NAME = '/^[A-Za-z0-9](?:[A-Za-z0-9_-]{0,58}[A-Za-z0-9])?$/D';

    /** No save is larger; an upload that says so is not one. */
    private const int LARGEST = 8_000_000_000;

    public function __construct(private readonly ServerFiles $files, private readonly Place $place, private readonly Console $console) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $active = $this->place->save();
        $version = Program::version($this->files);
        $all = [];
        foreach ($this->place->folders() as $folder) {
            foreach ($this->files->in($folder) as $entry) {
                // ".tmp.zip": the game is still writing it.
                if (! $entry['folder'] && preg_match('/^(.{1,150})\.zip$/Diu', $entry['name'], $part) === 1 && ! str_ends_with($entry['name'], '.tmp.zip')) {
                    $path = Place::join($folder, $entry['name']);
                    $all[$path] = ['file' => substr($path, 0, -4), 'name' => $part[1], 'size' => $entry['size'], 'changed' => $entry['changed'], 'active' => $path === $active, 'auto' => str_starts_with($entry['name'], '_autosave')];
                }
            }
        }
        // The one that is loaded first, then the newest: those are looked into as long as there is time.
        uasort($all, fn (array $a, array $b): int => $b['active'] <=> $a['active'] ?: strcmp($b['changed'], $a['changed']));
        $all = array_slice($all, 0, 500);
        $until = microtime(true) + self::LOOK;
        foreach ($all as $path => $one) {
            $looked = $this->known($path) || microtime(true) < $until;
            $about = $looked ? $this->about($path) : null;
            // In the root of a server an archive can be anything.
            if (! str_contains($path, '/') && $about === null) {
                unset($all[$path]);

                continue;
            }
            $all[$path] = $one + ['looked' => $looked, 'version' => $about['version'] ?? null, 'mods' => isset($about['mods']) ? count(self::added($about['mods'])) : null, 'newer' => Program::newer($about['version'] ?? null, $version)];
        }

        return array_values($all);
    }

    /** The mods beside those the game brings itself. @param list<array{name: string, version: string}> $mods @return list<array{name: string, version: string}> */
    public static function added(array $mods): array
    {
        return array_values(array_filter($mods, fn (array $one): bool => ! in_array($one['name'], Program::OWN, true)));
    }

    /** What a save says about itself; remembered until the file changes. @return array{version: string, mods: list<array{name: string, version: string}>|null}|null */
    public function about(string $path): ?array
    {
        $entry = $this->files->in(ServerFiles::above($path))[basename($path)] ?? null;
        if ($entry === null || $entry['folder'] || $entry['size'] === 0) {
            return null;
        }
        $key = $this->key($path, $entry);
        $found = Cache::get($key);
        if ($found === null) {
            $found = ['is' => SaveFile::read(fn (callable $take) => $this->files->pour($path, $take, 100))];
            Cache::put($key, $found, 7 * 86_400);
        }

        return $found['is'];
    }

    private function known(string $path): bool
    {
        return Cache::has($this->key($path, $this->files->in(ServerFiles::above($path))[basename($path)]));
    }

    /** @param array{size: int, changed: string} $entry */
    private function key(string $path, array $entry): string
    {
        return 'factorio:save:'.sha1($this->place->server->uuid."\0$path\0{$entry['size']}\0{$entry['changed']}");
    }

    /** Only what lies directly in one of the folders of the saves is a save here. */
    public function path(string $file): string
    {
        $path = Place::path("$file.zip");
        throw_unless($path === "$file.zip" && mb_strlen($file) <= 180 && in_array(ServerFiles::above($path), $this->place->folders(), true), new Refused('value', 422));

        return $path;
    }

    public function has(string $name): bool
    {
        return $this->files->size(Place::join($this->place->saves(), "$name.zip")) !== null;
    }

    public function real(string $file): string
    {
        $path = $this->path($file);
        throw_if($this->files->size($path) === null, new Refused('no_save', 404));

        return $path;
    }

    /** Before a copy of the save that is played: the game writes it down now, and is done with it. */
    public function saved(string $path): void
    {
        $state = $this->console->state();
        // While it stops, the game writes its save: a copy made now could be half a file.
        throw_if($state === 'stopping', new Refused('stopping'));
        if ($state === 'running' && $path === $this->place->save()) {
            throw_if($this->write() === null, new Refused('not_saved'));
            $this->files->fresh();
        }
    }

    public function write(int $seconds = 40): ?true
    {
        return $this->console->ask('/server-save', fn (array $new): ?true => array_any($new, fn (string $line): bool => str_contains($line, 'Saving finished')) ? true : null, $seconds);
    }

    /** @return string the id of the copy */
    public function keep(string $file, string $why, string $by): string
    {
        $path = $this->real($file);
        $this->saved($path);
        $id = self::id();
        $to = self::COPIES."/$id";
        $this->files->folder($to);
        try {
            // The note comes first: a copy that broke off half way is seen as one.
            $this->note($id, ['why' => $why, 'by' => $by, 'done' => false]);
            $this->files->copy($path, "$to/".basename($path));
            $this->note($id, ['why' => $why, 'by' => $by, 'done' => true]);
        } catch (\Throwable $problem) {
            // What did not fit or broke off is not left behind as a copy.
            rescue(fn () => $this->files->remove($to));
            throw $problem;
        }

        return $id;
    }

    /** The save the next start loads. A command that takes the newest one names none, so it is looked for. */
    public function played(): ?string
    {
        $path = $this->place->save();
        if ($path !== null || ! str_contains($this->place->server->startup, '--start-server-load-latest')) {
            return $path;
        }
        $saves = array_filter($this->files->in('saves'), fn (array $one): bool => ! $one['folder'] && str_ends_with($one['name'], '.zip') && ! str_ends_with($one['name'], '.tmp.zip'));
        uasort($saves, fn (array $a, array $b): int => strcmp($b['changed'], $a['changed']));
        $name = array_key_first($saves);

        return $name === null ? null : "saves/$name";
    }

    /**
     * A copy of the save that is played, before the mods are changed by hand: a world loses what a mod built in it once it is saved without the mod.
     * None, if the save was not written since a copy of it was made for such a change.
     */
    public function guard(string $by): void
    {
        $path = $this->played();
        $entry = $path === null ? null : $this->files->in(ServerFiles::above($path))[basename($path)] ?? null;
        if ($entry === null || $entry['folder'] || $entry['size'] === 0) {
            return;
        }
        $name = substr(basename($path), 0, -4);
        foreach ($this->copies(1000) as $copy) {
            if ($copy['save'] === $name && $copy['good'] && in_array($copy['why'], ['mods', 'version'], true) && $copy['at'] >= strtotime($entry['changed'])
                && $this->files->size(self::COPIES."/$copy[id]/".basename($path)) === $entry['size']) {
                return;
            }
        }
        $this->keep(substr($path, 0, -4), 'mods', $by);
    }

    /** Takes a save away, into a copy. The one that is loaded goes only while the server is off. */
    public function away(string $file, string $why, string $by): string
    {
        $path = $this->real($file);
        $path === $this->place->save() && $this->idle();
        $id = self::id();
        $to = self::COPIES."/$id";
        $this->files->folder($to);
        try {
            $this->note($id, ['why' => $why, 'by' => $by, 'done' => true]);
        } catch (Refused $full) {
            $this->files->remove($to);
            throw $full;
        }
        $this->files->move([['from' => $path, 'to' => "$to/".basename($path)]]);

        return $id;
    }

    /** Puts a copy back under its name. What stands there now becomes a copy of its own; the copy that is used stays. */
    public function back(string $id, string $by): string
    {
        $copy = $this->copy($id);
        throw_unless($copy['good'], new Refused('copy_damaged'));
        $file = Place::join($this->place->saves(), $copy['save']);
        $path = $this->path($file);
        $path === $this->place->save() && $this->idle();
        $ready = ServerFiles::OURS.'/coming/'.self::id();
        $this->files->folder($ready);
        try {
            // Copied first, and only then what lies there goes away: moving needs no room, so a full disk never leaves the server without its save.
            $this->files->copy(self::COPIES."/$id/{$copy['save']}.zip", "$ready/{$copy['save']}.zip");
            $this->files->size($path) === null || $this->away($file, 'restore', $by);
            $this->files->move([['from' => "$ready/{$copy['save']}.zip", 'to' => $path]]);
        } finally {
            rescue(fn () => $this->files->remove($ready));
        }

        return $file;
    }

    /** A second one under another name, where the start command finds it. */
    public function double(string $file, string $to): void
    {
        $path = $this->real($file);
        $this->free($to);
        $this->saved($path);
        $this->files->copy($path, Place::join($this->place->saves(), "$to.zip"));
    }

    public function rename(string $file, string $to): void
    {
        $path = $this->real($file);
        $this->free($to);
        $path === $this->place->save() && $this->idle();
        $this->files->move([['from' => $path, 'to' => Place::join($this->place->saves(), "$to.zip")]]);
    }

    /** Takes in what the browser uploaded, if it is a save, all of it is there and this version of the game can load it. */
    public function take(string $name, string $to): void
    {
        $this->free($to);
        throw_unless(preg_match('#^[^/\x00-\x1f\\\\]{1,120}\.zip$#Diu', $name) === 1, new Refused('not_a_save', 422));
        $from = self::ARRIVALS."/$name";
        throw_if($this->files->size($from) === null, new Refused('no_save', 404));
        try {
            $about = $this->about($from) ?? throw new Refused('not_a_save', 422);
            throw_if(Program::newer($about['version'], Program::version($this->files)), new Refused('save_newer', 422, ['version' => $about['version']]));
            Entries::check($this->files, $from, self::LARGEST);
        } catch (Refused $problem) {
            $this->files->remove($from);
            throw $problem;
        }
        $folder = $this->place->saves();
        $folder === '' || $this->files->folder($folder);
        $this->files->move([['from' => $from, 'to' => Place::join($folder, "$to.zip")]]);
    }

    public function forget(string $id): void
    {
        $this->copy($id);
        $this->files->remove(self::COPIES."/$id");
    }

    /** @return list<array<string, mixed>> the newest first */
    public function copies(int $most = 100): array
    {
        $ids = array_filter(array_map(strval(...), array_keys($this->files->in(self::COPIES))), self::isId(...));
        rsort($ids);

        return array_map($this->copy(...), array_slice($ids, 0, $most));
    }

    /** @return array{id: string, save: string, at: int, why: string, by: string, size: int, good: bool, version: string|null} */
    public function copy(string $id): array
    {
        throw_unless(self::isId($id) && isset($this->files->in(self::COPIES)[$id]), new Refused('no_copy', 404));
        $inside = $this->files->in(self::COPIES."/$id");
        $note = isset($inside['note.json']) && $inside['note.json']['size'] < 4000 ? json_decode((string) $this->files->text(self::COPIES."/$id/note.json", 4000), true) : null;
        $note = is_array($note) ? $note : [];
        $names = array_values(array_filter(array_map(strval(...), array_keys($inside)), fn (string $name): bool => preg_match('/\.zip$/iD', $name) === 1));
        $name = count($names) === 1 ? substr($names[0], 0, -4) : '';
        $about = $name === '' ? null : $this->about(self::COPIES."/$id/$names[0]");
        $why = $note['why'] ?? '';

        return ['id' => $id, 'save' => $name, 'at' => (int) \DateTimeImmutable::createFromFormat('Ymd-His', substr($id, 0, 15), new \DateTimeZone('UTC'))->getTimestamp(),
            'why' => in_array($why, ['hand', 'removed', 'restore', 'version', 'mods', 'plan'], true) ? $why : 'hand', 'by' => mb_substr(is_string($note['by'] ?? null) ? $note['by'] : '', 0, 60),
            'size' => array_sum(array_column($inside, 'size')), 'good' => $about !== null && ($note['done'] ?? true) !== false, 'version' => $about['version'] ?? null];
    }

    /** Only copies that were made by themselves are ever cleared away, the oldest first. */
    public function tidy(int $most): void
    {
        $own = array_values(array_filter($this->copies(1000), fn (array $copy): bool => in_array($copy['why'], ['restore', 'version', 'mods', 'plan'], true)));
        $old = array_slice($own, max(1, $most));
        $old === [] || $this->files->remove(...array_map(fn (array $copy): string => self::COPIES."/{$copy['id']}", $old));
    }

    /** The name can be used and nothing lies there yet. The game itself would write over a save without a word. */
    public function free(string $name): void
    {
        throw_unless(preg_match(self::NAME, $name) === 1, new Refused('bad_name', 422));
        throw_if(array_any(array_keys($this->files->in($this->place->saves())), fn (int|string $one): bool => strcasecmp((string) $one, "$name.zip") === 0), new Refused('name_taken', 409, ['name' => $name]));
    }

    private function idle(): void
    {
        throw_if($this->console->state() !== 'offline', new Refused('running'));
    }

    /** @param array<string, mixed> $note */
    private function note(string $id, array $note): void
    {
        $this->files->write(self::COPIES."/$id/note.json", (string) json_encode($note));
    }

    private static function id(): string
    {
        return gmdate('Ymd-His').'-'.bin2hex(random_bytes(2));
    }

    public static function isId(string $id): bool
    {
        return preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}$/D', $id) === 1;
    }
}
