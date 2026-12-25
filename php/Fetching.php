<?php

declare(strict_types=1);

namespace Factorio;

/**
 * Fetches mods from the portal: all files first, each compared with the checksum the portal names, then they are exchanged together. What they replace
 * is kept, so that the last change can be taken back.
 */
final class Fetching extends Task
{
    private const string NEW = ServerFiles::OURS.'/new-mods';

    protected function does(string $step): ?int
    {
        return match ($step) {
            'fetch' => $this->fetch(),
            'check' => $this->check(),
            'keep' => $this->keepSave('mods', 'swap'),
            'swap' => $this->swap(),
        };
    }

    private function fetch(): int
    {
        $data = $this->change->data;
        $at = $data['at'] ?? 0;
        $one = $data['files'][$at] ?? null;
        if ($one === null) {
            return $this->next('check');
        }
        if (! isset($data['size'])) {
            $at === 0 && $this->clear(self::NEW);
            $this->files->folder(self::NEW);
            $file = Portal::file($one['from'], Account::of($this->place->server) ?? throw new Refused('no_key'));
            $this->change->remember(['size' => $file['size'], 'got' => 0, 'moved' => time()]);
            $this->pull($file['url'], self::NEW, "$at.zip");

            return 1;
        }
        if (! $this->arrived(self::NEW."/$at.zip")) {
            return 2;
        }
        $this->change->remember(['at' => $at + 1, 'size' => null, 'got' => 0]);

        return 0;
    }

    /** One archive in one step: together they could take longer than a step may. */
    private function check(): int
    {
        $data = $this->change->data;
        $at = $data['checked'] ?? 0;
        $one = $data['files'][$at] ?? null;
        if ($one === null) {
            return $this->next('keep');
        }
        $path = self::NEW."/$at.zip";
        $hash = hash_init('sha1');
        $this->files->pour($path, fn (string $more) => hash_update($hash, $more), 300);
        throw_unless(hash_equals($one['sha1'], hash_final($hash)), new Refused('mod_damaged', 409, ['name' => $one['name']]));
        $info = (new Mods($this->files, $this->place))->arrived($path);
        throw_unless($info['name'] === $one['name'] && $info['version'] === $one['version'], new Refused('mod_damaged', 409, ['name' => $one['name']]));
        $this->change->remember(['checked' => $at + 1]);
        // Each file has tries of its own.
        $this->change->forceFill(['tries' => 0])->save();

        return 0;
    }

    private function swap(): ?int
    {
        // A schedule of the panel starts a server past everything here: then the mods stay as they are.
        throw_if($this->console->state() !== 'offline', new Refused('running'));
        $data = $this->change->data;
        $mods = new Mods($this->files, $this->place);
        if (! isset($data['go'])) {
            $there = $mods->installed();
            $go = [];
            foreach ([...array_column($data['files'], 'name'), ...$data['drop'] ?? []] as $name) {
                $go = [...$go, ...$there[$name]['files'] ?? []];
            }
            // Written down before the first file moves, so that a step that broke off knows what it had begun.
            $this->change->remember($data = ['go' => $go, 'list' => $mods->listText()] + $data);
        }
        $come = [];
        foreach ($data['files'] as $at => $one) {
            $come["{$one['name']}_{$one['version']}.zip"] = self::NEW."/$at.zip";
        }
        // A step that is done again: what already lies there is the new one and does not go.
        $waiting = array_filter($come, $this->files->has(...));
        $mods->exchange($come, array_values(array_diff($data['go'], array_keys(array_diff_key($come, $waiting)))), $this->change->old());
        throw_unless(array_all(array_keys($come), fn (string $file): bool => $this->files->has($this->place->mods()."/$file")), new Refused('gone'));
        $mods->set($data['switch'] + array_fill_keys(array_column($data['files'], 'name'), true));
        $this->clear(self::NEW);
        $this->change->remember(['came' => array_keys($come)]);
        $this->oneWayBack();

        $names = array_column($data['files'], 'name') ?: $data['drop'] ?? [] ?: array_keys($data['switch']);

        return $this->end('done', $data['files'] === [] && ($data['drop'] ?? []) !== [] ? 'mods_gone' : 'mods', ['names' => implode(', ', array_slice($names, 0, 20))]);
    }

    protected function back(): ?int
    {
        $data = $this->change->data;
        if (isset($data['go'])) {
            $mods = new Mods($this->files, $this->place);
            $old = $this->change->old();
            $folder = $this->place->mods();
            $came = $data['came'] ?? array_map(fn (array $one): string => "{$one['name']}_{$one['version']}.zip", $data['files'] ?? []);
            $kept = array_map(strval(...), array_keys($this->files->in($old)));
            // Something with the same name that was there before still lies where it was, if it was not moved yet.
            $away = array_values(array_filter($came, fn (string $file): bool => $this->files->has("$folder/$file") && (! in_array($file, $data['go'], true) || in_array($file, $kept, true))));
            $away === [] || $this->files->remove(...array_map(fn (string $file): string => "$folder/$file", $away));
            $moves = array_values(array_filter(array_intersect($data['go'], $kept), fn (string $file): bool => ! $this->files->has("$folder/$file")));
            $moves === [] || $this->files->move(array_map(fn (string $file): array => ['from' => "$old/$file", 'to' => "$folder/$file"], $moves));
            is_string($data['list'] ?? null) && $mods->put($data['list']);
        }
        $this->clear(self::NEW);
        $this->clear($this->change->old());

        return $this->undone('mods_back', []);
    }
}
