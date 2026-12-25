<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Support\Facades\Cache;
use ZipArchive;

/** The mods of a server: archives in the folder "mods", and mod-list.json, which says what is on. What the game brings itself stands in the same list. */
final class Mods
{
    public const string NAME = '#^(?!\.)[^/\\\\\x00-\x1f\x7f"<>|:*?]{1,100}$#Du';

    /** "name_1.2.3.zip" */
    private const string FILE = '/^(.{1,100})_(\d{1,5}\.\d{1,5}\.\d{1,5})(\.zip)?$/D';

    /** The largest mod of the portal has some hundred megabytes. */
    public const int LARGEST = 2_000_000_000;

    /** Archives whose first bytes do not hold info.json are read whole, but not many and no large ones in one request. */
    private const int WHOLE = 40_000_000;

    private int $read = 0;

    public function __construct(private readonly ServerFiles $files, private readonly Place $place) {}

    /** @return array{list: list<array<string, mixed>>, own: list<array<string, mixed>>, readable: bool, line: string|null} */
    public function all(): array
    {
        $list = $this->list();
        $line = Program::line(Program::version($this->files));
        $found = $this->installed();
        $on = [];
        foreach ($found as $name => $one) {
            $on[$name] = self::isOn($list, $name);
        }
        $own = $this->own($list);
        // What is there and switched on, with its version.
        $there = array_column(array_filter($own, fn (array $one): bool => $one['on']), 'version', 'name');
        foreach ($found as $name => $one) {
            $on[$name] && $there[$name] = $one['version'];
        }
        $all = [];
        foreach ($found as $name => $one) {
            $missing = $against = [];
            foreach (Needs::all($one['needs']) as $need) {
                $have = $there[$need['name']] ?? null;
                if ($need['kind'] === 'need' && ($have === null || ! Needs::met($need, $have))) {
                    $missing[] = $need['name'].($need['version'] === null ? '' : " {$need['op']} {$need['version']}");
                } elseif ($need['kind'] === 'against' && $have !== null && Needs::met($need, $have)) {
                    $against[] = $need['name'];
                }
            }
            $all[] = ['name' => $name, 'on' => $on[$name], 'missing' => $missing, 'against' => $against, 'fits' => $line === null || $one['line'] === null || $one['line'] === $line,
                'users' => $this->users($name, $found, $on)] + array_diff_key($one, ['needs' => 1, 'files' => 1]);
        }
        usort($all, fn (array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));

        return ['list' => $all, 'own' => array_map(fn (array $one): array => $one + ['users' => $this->users($one['name'], $found, $on)], $own), 'readable' => $list !== null, 'line' => $line];
    }

    /** What is switched on and cannot be without this one. @return list<string> */
    private function users(string $name, array $found, array $on): array
    {
        $all = [];
        foreach ($found as $other => $one) {
            if ($on[$other] && array_any(Needs::all($one['needs']), fn (array $need): bool => $need['kind'] === 'need' && $need['name'] === $name)) {
                $all[] = $other;
            }
        }

        return $all;
    }

    /** @return array<string, array<string, mixed>> by name; of several versions of one mod the game takes the newest */
    public function installed(): array
    {
        $all = [];
        $folder = $this->place->mods();
        foreach ($this->files->in($folder) as $file => $entry) {
            $file = (string) $file;
            $zip = str_ends_with($file, '.zip');
            if ($zip === $entry['folder'] || ! $zip && ! $entry['folder']) {
                continue;
            }
            $by = preg_match(self::FILE, $file, $part) === 1 ? ['name' => $part[1], 'version' => $part[2]] : null;
            $info = $zip ? $this->info("$folder/$file", $entry) : self::told((string) $this->files->text("$folder/$file/info.json", 200_000));
            if ($info === null && $by === null) {
                // A folder that holds no mod is nobody's business here, an archive that cannot be read is.
                if ($zip) {
                    $all[$file] ??= ['title' => $file, 'version' => '', 'versions' => [], 'line' => null, 'author' => '', 'needs' => [], 'size' => $entry['size'], 'good' => false, 'files' => [$file]];
                }

                continue;
            }
            $one = $info ?? $by + ['title' => $by['name'], 'line' => null, 'author' => '', 'needs' => []];
            $name = $one['name'];
            $files = [...$all[$name]['files'] ?? [], $file];
            $versions = [...$all[$name]['versions'] ?? [], $one['version']];
            if (! isset($all[$name]) || version_compare($one['version'], $all[$name]['version'], '>')) {
                $all[$name] = array_diff_key($one, ['name' => 1, 'whole' => 1]) + ['size' => $zip ? $entry['size'] : null, 'good' => ($one['whole'] ?? true) && ($info !== null || ! $zip || $entry['size'] > 0)];
            }
            $all[$name]['files'] = $files;
            $all[$name]['versions'] = $versions;
        }

        return $all;
    }

    /** @return list<array{name: string, version: string, on: bool}> the parts of the game that can be switched off */
    public function own(?array $list): array
    {
        $all = [];
        foreach (Program::OWN as $name) {
            $info = in_array($name, ['core'], true) ? null : self::told((string) $this->files->text("data/$name/info.json", 200_000));
            if ($info !== null) {
                $needs = array_values(array_filter(Needs::all($info['needs']), fn (array $one): bool => $one['kind'] === 'need' && $one['name'] !== 'base'));
                $all[] = ['name' => $name, 'version' => $info['version'], 'on' => $name === 'base' || self::isOn($list, $name), 'needs' => array_column($needs, 'name')];
            }
        }

        return $all;
    }

    /** @return array{name: string, version: string, title: string, line: string|null, author: string, needs: list<string>}|null */
    private function info(string $path, array $entry): ?array
    {
        $key = 'factorio:mod:'.sha1($this->place->server->uuid."\0$path\0{$entry['size']}\0{$entry['changed']}");
        $found = Cache::get($key);
        if ($found === null) {
            $text = $entry['size'] === 0 ? null : Beginning::find($this->files->head($path, 131_072) ?? '', '#^[^/]{1,250}/info\.json$#D', 200_000);
            if ($text === null && $entry['size'] > 0 && $entry['size'] <= self::WHOLE) {
                if (++$this->read > 12) {
                    return null;
                }
                $text = $this->whole($path);
            }
            $found = ['is' => self::told((string) $text)];
            Cache::put($key, $found, 30 * 86_400);
        }

        return $found['is'];
    }

    private function whole(string $path): ?string
    {
        $here = tempnam(sys_get_temp_dir(), 'factorio');
        try {
            $file = fopen($here, 'wb');
            $this->files->pour($path, fn (string $more) => fwrite($file, $more), 20);
            fclose($file);
            $zip = new ZipArchive;
            if ($zip->open($here, ZipArchive::RDONLY) !== true) {
                return null;
            }
            for ($n = 0; $n < min($zip->numFiles, 50_000); $n++) {
                if (preg_match('#^[^/]{1,250}/info\.json$#D', (string) $zip->getNameIndex($n)) === 1) {
                    $text = $zip->getFromIndex($n, 200_000);

                    return $text === false ? null : $text;
                }
            }

            return null;
        } finally {
            unlink($here);
        }
    }

    /** @return array{name: string, version: string, title: string, line: string|null, author: string, needs: list<string>}|null */
    public static function told(string $text): ?array
    {
        $info = json_decode(str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text, true, 16);
        if (! is_array($info) || ! is_string($info['name'] ?? null) || preg_match(self::NAME, $info['name']) !== 1 || ! is_string($info['version'] ?? null) || preg_match('/^\d{1,5}\.\d{1,5}(?:\.\d{1,5})?$/D', $info['version']) !== 1) {
            return null;
        }
        $line = $info['factorio_version'] ?? null;
        $needs = $info['dependencies'] ?? [];

        return ['name' => $info['name'], 'version' => $info['version'], 'title' => Say::line(is_string($info['title'] ?? null) ? $info['title'] : '', 100) ?: $info['name'], 'line' => is_string($line) ? Program::line($line) : null,
            'author' => Say::line(is_string($info['author'] ?? null) ? $info['author'] : '', 60), 'needs' => array_values(array_filter(is_array($needs) ? $needs : [], is_string(...))),
            // The game does not start with a mod that says neither of these.
            'whole' => is_string($info['title'] ?? null) && is_string($info['author'] ?? null)];
    }

    private function listFile(): string
    {
        return $this->place->mods().'/mod-list.json';
    }

    public function listText(): ?string
    {
        return $this->files->text($this->listFile(), 1_000_000);
    }

    /** @return array<string, bool>|null name => on; null: there is a list and it cannot be read */
    public function list(): ?array
    {
        $text = $this->listText();
        if ($text === null) {
            return [];
        }
        $data = json_decode($text, true, 16);
        if (! is_array($data) || ! is_array($data['mods'] ?? null)) {
            return null;
        }
        $all = [];
        foreach ($data['mods'] as $one) {
            is_array($one) && is_string($one['name'] ?? null) && $all[$one['name']] = ($one['enabled'] ?? false) === true;
        }

        return $all;
    }

    public function on(string $name): bool
    {
        return self::isOn($this->list(), $name);
    }

    /** The game switches on what it finds and does not have in its list yet. */
    private static function isOn(?array $list, string $name): bool
    {
        return $list[$name] ?? true;
    }

    /** @param array<string, bool|null> $changes null takes the line out. Everything else in the file stays, also what is not known here. */
    public function set(array $changes): void
    {
        throw_if($this->list() === null, new Refused('mods_unreadable'));
        $data = json_decode($this->listText() ?? '{"mods":[{"name":"base","enabled":true}]}', false, 16);
        $lines = [];
        foreach ($data->mods as $one) {
            $name = is_object($one) ? $one->name ?? null : null;
            if (is_string($name) && array_key_exists($name, $changes)) {
                if ($changes[$name] === null) {
                    continue;
                }
                $one->enabled = $changes[$name];
                // A version that was pinned may be another one now.
                unset($one->version, $changes[$name]);
            }
            $lines[] = $one;
        }
        foreach ($changes as $name => $on) {
            $on === null || $lines[] = (object) ['name' => (string) $name, 'enabled' => $on];
        }
        $data->mods = $lines;
        $this->files->folder($this->place->mods());
        $this->files->write($this->listFile(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    }

    /**
     * On: what it needs and is there goes on with it. Off: what cannot be without it goes off with it, or the game would not start.
     *
     * @return list<string> everything that was switched
     */
    public function turn(string $name, bool $on): array
    {
        $list = $this->list() ?? throw new Refused('mods_unreadable');
        $found = $this->installed();
        $own = array_column($this->own($list), null, 'name');
        throw_unless($name !== 'base' && (isset($found[$name]) || isset($own[$name])), new Refused('no_mod', 404));
        $needs = [];
        foreach ($own as $one) {
            $needs[$one['name']] = $one['needs'];
        }
        foreach ($found as $other => $one) {
            $needs[$other] = array_column(array_filter(Needs::all($one['needs']), fn (array $need): bool => $need['kind'] === 'need' && $need['name'] !== 'base'), 'name');
        }
        $changes = [];
        $open = [$name];
        while ($open !== []) {
            $now = array_pop($open);
            if (isset($changes[$now]) || ! isset($needs[$now])) {
                continue;
            }
            if ($now !== $name && self::isOn($list, (string) $now) === $on) {
                continue;
            }
            $changes[$now] = $on;
            $open = [...$open, ...($on ? $needs[$now] : array_keys(array_filter($needs, fn (array $all): bool => in_array($now, $all, true))))];
        }
        $this->set($changes);

        return array_map(strval(...), array_keys($changes));
    }

    /**
     * Puts archives into the folder of the mods and takes others out of it; what goes is kept for the way back.
     *
     * @param  array<string, string>  $come  name of the file => where it lies now
     * @param  list<string>  $go  names of files
     */
    public function exchange(array $come, array $go, string $keep): void
    {
        $folder = $this->place->mods();
        $this->files->folder($folder);
        $go = array_values(array_filter($go, fn (string $file): bool => $this->files->has("$folder/$file")));
        if ($go !== []) {
            $this->files->folder($keep);
            $this->files->move(array_map(fn (string $file): array => ['from' => "$folder/$file", 'to' => "$keep/$file"], $go));
        }
        $come = array_filter($come, fn (string $from): bool => $this->files->has($from));
        $come === [] || $this->files->move(array_map(fn (string $file, string $from): array => ['from' => $from, 'to' => "$folder/$file"], array_keys($come), $come));
    }

    public function put(string $text): void
    {
        $this->files->write($this->listFile(), $text);
    }

    /**
     * The parts of the game that have to be switched off by name after a change of the version: a part that stands in no line of the list is on, and an
     * older version takes the lines of parts it does not have out of the list. Left alone, a world played without Space Age would be given it.
     *
     * @param  list<array{name: string, needs: list<string>}>  $own  what this version of the game brings
     * @param  array<string, bool>  $list
     * @param  list<string>  $played  the mods the save in use was played with
     * @return list<string>
     */
    public static function unwanted(array $own, array $list, array $played): array
    {
        $needs = array_column($own, 'needs', 'name');
        unset($needs['base']);
        $on = [];
        $open = array_keys(array_filter($needs, fn (array $all, string $name): bool => $list[$name] ?? in_array($name, $played, true), ARRAY_FILTER_USE_BOTH));
        while ($open !== []) {
            $name = array_pop($open);
            if (! isset($on[$name])) {
                $on[$name] = true;
                $open = [...$open, ...$needs[$name] ?? []];
            }
        }

        return array_values(array_filter(array_keys($needs), fn (string $name): bool => ! isset($list[$name]) && ! isset($on[$name])));
    }

    /** What is wrong with an archive that came from outside, or what it says about itself. */
    public function arrived(string $path): array
    {
        Entries::check($this->files, $path, self::LARGEST);
        $this->files->fresh();
        $entry = $this->files->in(ServerFiles::above($path))[basename($path)] ?? throw new Refused('gone', 404);

        return $this->info($path, $entry) ?? throw new Refused('not_a_mod', 422);
    }
}
