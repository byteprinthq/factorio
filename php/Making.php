<?php

declare(strict_types=1);

namespace Factorio;

/** Draws a picture of a map, or makes a new one, with the program of the server itself. It is made beside the saves and put among them only when it is whole. */
final class Making extends Task
{
    public const string PICTURES = ServerFiles::OURS.'/pictures';

    /** So many pictures are kept. */
    private const int KEPT = 6;

    private const string PNG = "\x89PNG\r\n\x1a\n";

    protected function does(string $step): ?int
    {
        return match ($step) {
            'write' => $this->write(),
            'start' => $this->start(),
            'wait' => $this->wait(),
            'stop' => $this->stop(),
            'take' => $this->take(),
        };
    }

    private function write(): int
    {
        throw_if($this->console->state() !== 'offline', new Refused('running'));
        $data = $this->change->data;
        $this->clear(Job::FOLDER);
        $this->files->folder(Job::FOLDER.'/write');
        $args = ['--config', Job::FOLDER.'/config.ini', '--mod-directory', './'.$this->place->mods()];
        if (isset($data['exchange'])) {
            $args = [...$args, '--exchange-string', $data['exchange']];
        } else {
            $this->files->write(Job::FOLDER.'/gen.json', $data['gen']);
            $this->files->write(Job::FOLDER.'/map.json', $data['map']);
            $args = [...$args, '--map-gen-settings', Job::FOLDER.'/gen.json', '--map-settings', Job::FOLDER.'/map.json'];
        }
        if (isset($data['seed'])) {
            $args = [...$args, '--map-gen-seed', (string) $data['seed']];
        }
        if ($this->change->kind === 'map') {
            $args = ['--create', Job::FOLDER."/{$this->change->version}.zip", ...$args];
        } else {
            $args = ['--generate-map-preview', Job::FOLDER.'/map.png', '--map-preview-size', (string) $data['wide'], ...$args];
            $data['ores'] === [] || $args = [...$args, '--report-quantities', implode(',', $data['ores'])];
            $data['planet'] === 'nauvis' || $args = [...$args, '--map-preview-planet', $data['planet']];
        }
        $this->files->write(Job::FOLDER.'/config.ini', Job::config());
        $this->files->write(Job::FOLDER.'/args', implode("\n", $args)."\n");
        $this->files->write(Job::SCRIPT, Job::script($this->place->program()));

        return $this->next('start');
    }

    private function start(): int
    {
        Job::in($this->place->server->startup) || $this->startup(Job::PREFIX.$this->place->server->startup);
        // A second try finds the first one at work.
        if ($this->console->state() === 'offline' && ! $this->files->has(Job::FOLDER.'/code')) {
            $this->power('start');
        }
        $this->change->remember(['began' => time()]);

        return $this->next('wait');
    }

    private function wait(): int
    {
        if ($this->files->has(Job::FOLDER.'/code')) {
            return $this->next('stop');
        }
        $since = time() - $this->change->data['began'];
        // Switched off by somebody, or the machine had no room for it.
        // The script takes itself away when it begins: while it is there a busy node has not come to it yet.
        throw_if($since > 15 && $this->console->state() === 'offline' && ($since > 90 || ! $this->files->has(Job::SCRIPT)), new Refused('job_lost'));
        throw_if($since > Job::LONGEST + 90, new Refused('job_slow'));

        return 2;
    }

    private function stop(): int
    {
        $this->off();

        return $this->next('take');
    }

    /** Off and with its own start command again, whatever happened. */
    private function off(): void
    {
        for ($n = 0; ($state = $this->console->state()) !== 'offline' && $n < 30; $n++) {
            if ($n === 0) {
                rescue(fn () => $this->power('stop'), report: false);
            } elseif ($n === 20) {
                $this->power('kill');
            }
            sleep(1);
        }
        throw_if($state !== 'offline', new Refused('not_stopped'));
        Job::in($this->place->server->startup) && $this->startup(Job::without($this->place->server->startup));
        $this->files->fresh();
        $this->clear(Job::SCRIPT);
    }

    private function take(): ?int
    {
        $out = (string) $this->files->head(Job::FOLDER.'/out.txt', 200_000);
        $code = trim((string) $this->files->text(Job::FOLDER.'/code', 20));
        throw_if($code === '124' || $code === '137', new Refused($code === '124' ? 'job_slow' : 'job_lost'));
        throw_if($code !== '0', new Refused('job_failed', 409, ['reason' => Job::reason($out)]));

        return $this->change->kind === 'map' ? $this->map() : $this->picture($out);
    }

    private function picture(string $out): null
    {
        $size = $this->files->size(Job::FOLDER.'/map.png') ?? 0;
        throw_unless($size > 100 && $size < 40_000_000 && $this->files->head(Job::FOLDER.'/map.png', 8) === self::PNG, new Refused('job_failed', 409, ['reason' => Job::reason($out)]));
        $data = $this->change->data;
        $this->files->folder(self::PICTURES);
        $name = (string) $this->change->id;
        $this->files->write(self::PICTURES."/$name.json", (string) json_encode(['at' => time(), 'seed' => $data['seed'] ?? null, 'planet' => $data['planet'], 'wide' => $data['wide'], 'preset' => $data['preset'] ?? null, 'exchange' => isset($data['exchange']), 'amounts' => (object) Job::amounts($out)]));
        $this->files->move([['from' => Job::FOLDER.'/map.png', 'to' => self::PICTURES."/$name.png"]]);
        $this->clear(Job::FOLDER);
        $old = array_slice(self::pictures($this->files), self::KEPT);
        $old === [] || $this->files->remove(...array_merge(...array_map(fn (array $one): array => [self::PICTURES."/{$one['id']}.png", self::PICTURES."/{$one['id']}.json"], $old)));
        $this->change->remember(['gen' => null, 'map' => null]);

        return $this->end('done', null);
    }

    private function map(): null
    {
        $name = $this->change->version;
        $made = Job::FOLDER."/$name.zip";
        $saves = new Saves($this->files, $this->place, $this->console);
        $to = Place::join($this->place->saves(), "$name.zip");
        // Done already by a try that broke off right after it.
        if ($this->files->has($made)) {
            throw_if($saves->about($made) === null, new Refused('job_failed', 409, ['reason' => '']));
            $saves->free($name);
            $this->place->saves() === '' || $this->files->folder($this->place->saves());
            $this->files->move([['from' => $made, 'to' => $to]]);
        }
        throw_unless($this->files->has($to), new Refused('gone'));
        $data = $this->change->data;
        if (! isset($data['exchange'])) {
            // The values that stood there go into the history: they may have been written by hand, perhaps with a fault the page could not read.
            foreach ([$this->place->mapGen() => $data['gen'], $this->place->map() => $data['map']] as $path => $new) {
                $was = $this->files->text($path);
                if ($was !== null && $was !== $new) {
                    $this->files->folder(History::FOLDER);
                    $this->files->write(History::FOLDER.'/before-'.basename($path), $was);
                }
                $this->files->write($path, $new);
            }
        }
        ($data['load'] ?? false) && SavesController::load($this->place, $name, $this->user());
        $this->clear(Job::FOLDER);
        $this->change->remember(['gen' => null, 'map' => null]);

        return $this->end('done', 'map_made', ['save' => $name]);
    }

    protected function back(): ?int
    {
        // Something else may have started the game itself; only what this began is switched off.
        if (Job::in($this->place->server->startup)) {
            $this->off();
        }
        $this->clear(Job::SCRIPT);
        $this->clear(Job::FOLDER);

        return $this->undone('', []);
    }

    /** @return list<array<string, mixed>> the newest first */
    public static function pictures(ServerFiles $files): array
    {
        $all = [];
        $there = $files->in(self::PICTURES);
        foreach ($there as $name => $entry) {
            if (preg_match('/^(\d{1,18})\.png$/D', (string) $name, $part) === 1) {
                $note = isset($there["$part[1].json"]) ? json_decode((string) $files->text(self::PICTURES."/$part[1].json", 20_000), true, 5) : null;
                $note = is_array($note) ? $note : [];
                $all[] = ['id' => (int) $part[1], 'at' => is_int($note['at'] ?? null) ? $note['at'] : (int) strtotime($entry['changed']), 'seed' => is_int($note['seed'] ?? null) ? $note['seed'] : null, 'planet' => in_array($note['planet'] ?? null, Land::PLANETS, true) ? $note['planet'] : 'nauvis',
                    'wide' => is_int($note['wide'] ?? null) ? $note['wide'] : 1024, 'preset' => is_string($note['preset'] ?? null) ? Say::line($note['preset'], 60) : null, 'exchange' => ($note['exchange'] ?? false) === true,
                    'amounts' => (object) array_filter(is_array($note['amounts'] ?? null) ? $note['amounts'] : [], is_int(...))];
            }
        }
        usort($all, fn (array $a, array $b): int => $b['id'] <=> $a['id']);

        return $all;
    }

    /** The picture itself, looked at: what lies on the server could have been put there by anybody. */
    public static function drawn(ServerFiles $files, int $id): string
    {
        $path = self::PICTURES."/$id.png";
        $size = $files->size($path) ?? throw new Refused('gone', 404);
        throw_if($size > 12_000_000, new Refused('gone', 404));
        $png = $files->head($path, $size) ?? '';
        throw_unless(strlen($png) === $size && str_starts_with($png, self::PNG), new Refused('gone', 404));

        return $png;
    }
}
