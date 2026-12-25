<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;

final class SavesController extends Controller
{
    use Guards;
    use Hands;

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', ...self::READ);
        $saves = self::saves($server, $place);
        $path = $place->save();
        $user = $request->user();

        return new JsonResponse(['state' => (new Console($server))->state(), 'saves' => $saves->all(), 'copies' => $saves->copies(), 'next' => $path === null ? null : substr(basename($path), 0, -4), 'most' => $this->most($server),
            'upload' => $server->node->upload_size * 1024 * 1024, 'why' => $path === null ? 'fixed' : $place->bound->refusal('save', $user), 'version' => Program::version(new ServerFiles($server))]);
    }

    /** What the next start loads. A save the game wrote by itself would be written over by it later, so that one is loaded under a name of its own. */
    public function choose(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', ...self::WRITE);
        $file = $this->file($request);
        $name = $this->alone($server, function () use ($request, $server, $place, $file): string {
            $files = new ServerFiles($server);
            $saves = self::saves($server, $place, $files);
            $path = $saves->real($file);
            $about = $saves->about($path) ?? throw new Refused('not_a_save');
            throw_if(Program::newer($about['version'], Program::version($files)), new Refused('save_newer', 409, ['version' => $about['version']]));
            $name = substr(basename($path), 0, -4);
            if (ServerFiles::above($path) !== $place->saves() || str_starts_with($name, '_autosave')) {
                self::allowed($place, 'x', $request->user());
                $name = (trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $name), '_-') ?: 'save').'-'.gmdate('Ymd-His');
                $saves->double($file, $name);
            }
            self::load($place, $name, $request->user());

            return $name;
        });
        $this->log($server, 'save_chosen', ['save' => $name]);

        return $this->index($request, $server->refresh());
    }

    public function keep(Request $request, Server $server): JsonResponse
    {
        return $this->change($request, $server, 'save_kept', function (Saves $saves, string $file, string $by) use ($server): void {
            $most = $this->most($server);
            throw_if($most > 0 && count(array_filter($saves->copies(1000), fn (array $one): bool => $one['why'] === 'hand')) >= $most, new Refused('copies_full', 409, ['most' => $most]));
            $saves->keep($file, 'hand', $by);
        });
    }

    public function double(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'saves', ...self::WRITE);
        $to = $this->to($request);

        return $this->change($request, $server, 'save_doubled', fn (Saves $saves, string $file) => $saves->double($file, $to));
    }

    public function rename(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', ...self::WRITE);
        $to = $this->to($request);

        return $this->change($request, $server, 'save_renamed', function (Saves $saves, string $file) use ($request, $place, $to): void {
            $loaded = $saves->path($file) === $place->save();
            $loaded && self::allowed($place, $to, $request->user());
            $saves->rename($file, $to);
            $loaded && self::load($place, $to, $request->user());
        });
    }

    public function away(Request $request, Server $server): JsonResponse
    {
        return $this->change($request, $server, 'save_away', fn (Saves $saves, string $file, string $by) => $saves->away($file, 'removed', $by), 'file.delete');
    }

    public function back(Request $request, Server $server, string $copy): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', 'file.delete', ...self::WRITE);
        $saves = self::saves($server, $place);
        $file = $this->alone($server, fn (): string => $saves->back($copy, $request->user()->username));
        $this->log($server, 'save_back', ['save' => basename($file)]);

        return $this->index($request, $server);
    }

    public function forget(Request $request, Server $server, string $copy): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', 'file.delete', ...self::READ);
        $saves = self::saves($server, $place);
        $about = $saves->copy($copy);
        $this->alone($server, fn () => $saves->forget($copy));
        $this->log($server, 'copy_deleted', ['save' => $about['save']]);

        return $this->index($request, $server);
    }

    /** What was uploaded is looked at before it lies among the saves. */
    public function take(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', ...self::WRITE);
        $file = (string) $request->validate(['file' => ['required', 'string', 'max:125']])['file'];
        $to = $this->to($request);
        $saves = self::saves($server, $place);
        $this->alone($server, fn () => $saves->take($file, $to));
        $this->log($server, 'save_taken', ['save' => $to]);

        return $this->index($request, $server);
    }

    /** For the browser, straight from the node. A save that is being played is written down first. */
    public function link(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', ...self::READ);
        $data = $request->validate(['file' => ['nullable', 'string', 'max:180'], 'copy' => ['nullable', 'string', 'max:30']]);
        $saves = self::saves($server, $place);
        if (isset($data['copy'])) {
            $copy = $saves->copy($data['copy']);
            throw_if($copy['save'] === '', new Refused('copy_damaged'));
            $path = Saves::COPIES."/$data[copy]/$copy[save].zip";
        } else {
            $path = $saves->real((string) ($data['file'] ?? ''));
            $request->user()->can('control.console', $server) && $saves->saved($path);
        }

        return new JsonResponse(['url' => $this->download($request, $server, $path)]);
    }

    public function upload(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'saves', ...self::WRITE);

        return new JsonResponse($this->uploading($request, $server));
    }

    private function change(Request $request, Server $server, string $log, \Closure $work, string ...$more): JsonResponse
    {
        $place = $this->may($request, $server, 'saves', ...self::WRITE, ...$more);
        $file = $this->file($request);
        $saves = self::saves($server, $place);
        $this->alone($server, function () use ($work, $saves, $file, $request): void {
            $work($saves, $file, $request->user()->username);
            $saves->tidy(self::kept());
        });
        $this->log($server, $log, ['save' => basename($file)]);

        return $this->index($request, $server->refresh());
    }

    /** How many copies made by themselves stay. */
    public static function kept(): int
    {
        return (int) ((new ExtensionSettings('factorio'))->get('copies') ?? 20);
    }

    /** May this person decide what is loaded, and does the egg take this name? Asked before anything is moved. */
    public static function allowed(Place $place, string $name, User $user): void
    {
        $value = self::written($place, $name);
        $why = $place->save() === null ? 'fixed' : $place->bound->refusal('save', $user);
        throw_if($why !== null, new Refused($why === 'startup' ? 'startup' : 'save_fixed', 403));
        throw_unless($place->bound->takes('save', $value), new Refused('rule', 422, ['name' => $name]));
    }

    public static function load(Place $place, string $name, User $user): void
    {
        $value = self::written($place, $name);
        if ($place->bound->value('save') !== $value) {
            self::allowed($place, $name, $user);
            $place->bound->set('save', $value);
        }
    }

    /** Written like the path that stands there now: "./saves/x.zip" and "/home/container/saves/x.zip" stay as they were. */
    private static function written(Place $place, string $name): string
    {
        $now = (string) $place->bound->value('save');

        return (str_contains($now, '/') ? dirname($now).'/' : '')."$name.zip";
    }

    private function file(Request $request): string
    {
        return (string) $request->validate(['file' => ['required', 'string', 'max:180']])['file'];
    }

    private function to(Request $request): string
    {
        return (string) $request->validate(['to' => ['required', 'string', 'max:60']])['to'];
    }

    private function most(Server $server): int
    {
        return (int) Allowed::limit($server, 'copies', 0);
    }

    public static function saves(Server $server, Place $place, ?ServerFiles $files = null): Saves
    {
        return new Saves($files ?? new ServerFiles($server), $place, new Console($server));
    }
}
