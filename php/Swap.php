<?php

declare(strict_types=1);

namespace Factorio;

/**
 * Puts another version of the program on a server: fetch, compare with the checksum, unpack, look, copy the save, exchange. Nothing of the program that
 * lies there now is touched before the new one was found whole, and what is taken out is kept for the way back.
 */
final class Swap extends Task
{
    private const string FILE = 'program.tar.xz';

    protected function does(string $step): ?int
    {
        return match ($step) {
            'fetch' => $this->fetch(),
            'sum' => $this->sum(),
            'unpack' => $this->unpack(),
            'look' => $this->look(),
            'keep' => $this->keepSave('version', 'swap'),
            'swap' => $this->swap(),
        };
    }

    private function fetch(): int
    {
        if (! isset($this->change->data['size'])) {
            $file = Releases::file($this->change->version);
            $this->clear(Program::ARRIVAL);
            $this->files->folder(Program::ARRIVAL);
            $this->change->remember(['size' => $file['size'], 'got' => 0, 'moved' => time()]);
            $this->pull($file['url'], Program::ARRIVAL, self::FILE);

            return 3;
        }

        return $this->arrived(Program::ARRIVAL.'/'.self::FILE) ? $this->next('sum') : 3;
    }

    /** The archive is read back from the node once, so what lies there is what is compared. */
    private function sum(): int
    {
        $sum = Releases::sum($this->change->version);
        if ($sum !== null) {
            $hash = hash_init('sha256');
            $this->files->pour(Program::ARRIVAL.'/'.self::FILE, fn (string $more) => hash_update($hash, $more), 350);
            throw_unless(hash_equals($sum, hash_final($hash)), new Refused('damaged'));
        }
        $this->change->remember(['summed' => $sum !== null]);

        return $this->next('unpack');
    }

    private function unpack(): int
    {
        $this->files->unpack(Program::ARRIVAL, self::FILE);

        return $this->next('look');
    }

    private function look(): int
    {
        $from = Program::ARRIVAL.'/factorio';
        throw_unless(($this->files->size("$from/".Program::MAIN) ?? 0) > 1_000_000, new Refused('damaged'));
        $info = json_decode((string) $this->files->text("$from/data/base/info.json", 20_000), true);
        throw_unless(($info['version'] ?? null) === $this->change->version, new Refused('damaged'));
        $names = [];
        foreach ($this->files->in($from) as $name => $entry) {
            $name = (string) $name;
            // In "data" lie the settings of the person, too: only what the archive brings is exchanged, never the folder.
            if ($name === 'data' && $entry['folder']) {
                foreach (array_keys($this->files->in("$from/data")) as $inner) {
                    $names[] = "data/$inner";
                }
            } elseif (! str_starts_with($name, '.')) {
                $names[] = $name;
            }
        }
        // Parts of the game an older version does not have would be taken for mods by it.
        foreach (Program::OWN as $own) {
            in_array("data/$own", $names, true) || ! $this->files->has("data/$own") || $names[] = "data/$own";
        }
        $this->change->remember(['names' => $names, 'old' => array_values(array_filter($names, $this->files->has(...)))]);

        return $this->next('keep');
    }

    private function swap(): ?int
    {
        $this->idle();
        $data = $this->change->data;
        $old = $this->change->old();
        $from = Program::ARRIVAL.'/factorio';
        $this->files->folder("$old/data");
        // What the archive no longer has in it was moved into place by a try before this one, and stays.
        $left = array_filter($data['names'], fn (string $name): bool => $this->files->has("$from/$name") || in_array($name, $data['old'], true) && ! $this->files->has("$old/$name"));
        $this->shift(array_intersect($left, $data['old']), '', $old);
        $this->files->folder('data');
        $this->shift($data['names'], $from, '');
        $this->files->runnable(Program::MAIN);
        throw_unless($this->files->has(Program::MAIN) && Program::version($this->files) === $this->change->version, new Refused('damaged'));
        $this->clear(Program::ARRIVAL);
        // The egg installs the version that stands in its variable: a number there would bring the old one back with the next installation.
        $pinned = $this->place->bound->named('FACTORIO_VERSION');
        if ($pinned !== null && $pinned !== $this->change->version && preg_match('/^\d/', $pinned) === 1 && $this->place->bound->setNamed('FACTORIO_VERSION', $this->change->version, $this->user())) {
            $this->change->remember(['pinned' => $pinned]);
        }
        $this->keepParts();
        $this->oneWayBack();

        return $this->end('done', 'version', ['version' => $this->change->version]);
    }

    protected function back(): ?int
    {
        $data = $this->change->data;
        $old = $this->change->old();
        if (isset($data['names']) && $this->files->has($old)) {
            $this->idle();
            $gone = ServerFiles::OURS.'/gone';
            $this->clear($gone);
            $this->files->folder("$gone/data");
            // What the new version brought goes: where the old one still waits, or where there was none.
            $this->shift(array_filter($data['names'], fn (string $name): bool => $this->files->has("$old/$name") || ! in_array($name, $data['old'], true)), '', $gone);
            $this->shift($data['old'], $old, '');
            $this->clear($gone);
            isset($data['pinned']) && $this->place->bound->setNamed('FACTORIO_VERSION', $data['pinned'], $this->user());
        }
        $this->clear(Program::ARRIVAL);
        $this->clear($old);
        $this->keepParts();

        return $this->undone('version_back', ['version' => (string) $this->change->was]);
    }

    /** Space Age and the other parts stay as the world was played. The exchange is done by then, so nothing here may undo it. */
    private function keepParts(): void
    {
        rescue(function (): void {
            $saves = new Saves($this->files, $this->place, $this->console);
            $path = $saves->played();
            $about = $path === null || $this->files->size($path) === null ? null : $saves->about($path);
            $mods = new Mods($this->files, $this->place);
            $list = $mods->list();
            if (isset($about['mods']) && $list !== null) {
                $off = Mods::unwanted($mods->own($list), $list, array_column($about['mods'], 'name'));
                $off === [] || $mods->set(array_fill_keys($off, false));
            }
        });
    }

    private function idle(): void
    {
        throw_if($this->console->state() !== 'offline', new Refused('running'));
    }

    /** Moves what is in $from and not yet in $to. @param array<array-key, string> $names */
    private function shift(array $names, string $from, string $to): void
    {
        $moves = [];
        foreach ($names as $name) {
            [$here, $there] = [Place::join($from, $name), Place::join($to, $name)];
            $this->files->has($here) && ! $this->files->has($there) && $moves[] = ['from' => $here, 'to' => $there];
        }
        $moves === [] || $this->files->move($moves);
    }
}
