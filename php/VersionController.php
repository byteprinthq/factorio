<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class VersionController extends Controller
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'version', ...self::READ);
        $files = new ServerFiles($server);
        $all = Releases::all();
        $now = Program::version($files);
        $path = $place->save();
        $about = $path === null ? null : rescue(fn (): ?array => (new Saves($files, $place, new Console($server)))->about($path), null, false);
        $mods = (new Mods($files, $place))->all()['list'];

        return new JsonResponse(['state' => (new Console($server))->state(), 'now' => $now, 'stable' => $all['stable'] ?? null, 'experimental' => $all['experimental'] ?? null, 'all' => $all === null ? null : array_slice($all['all'], 0, 80),
            'open' => Allowed::limit($server, 'version', true) !== false, 'pinned' => $place->bound->named('FACTORIO_VERSION'), 'save' => $about === null ? null : ['name' => substr(basename((string) $path), 0, -4), 'version' => $about['version']],
            'mods' => array_values(array_map(fn (array $one): array => ['title' => $one['title'], 'line' => $one['line']], array_filter($mods, fn (array $one): bool => $one['on']))),
            'change' => Change::last($server, 'version')?->shown(), 'busy' => Change::runs($server), 'back' => $this->returnable($server, $files) !== null]);
    }

    /** The last change of the version, if what was there before is still kept. */
    private function returnable(Server $server, ServerFiles $files): ?Change
    {
        $last = Change::last($server, 'version');

        return $last !== null && $last->state === 'done' && $files->has($last->old()) ? $last : null;
    }

    public function change(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'version', 'file.delete', ...self::WRITE);
        $version = (string) $request->validate(['version' => ['required', 'string', 'max:20']])['version'];
        throw_if(Allowed::limit($server, 'version', true) === false, new Refused('plan', 403));
        throw_unless(in_array($version, Releases::all()['all'] ?? [], true), new Refused('no_version', 404));
        $this->off($server);
        $files = new ServerFiles($server);
        $was = Program::version($files);
        throw_if($was === $version, new Refused('same_version'));
        // The list also names versions whose archive is no longer given out; that is said before anything begins.
        Releases::file($version);
        $change = $this->alone($server, fn (): Change => Change::begin($server, $request->user()->id, 'version', 'fetch', $was, $version));
        Work::dispatch($change->id);
        $this->log($server, 'version_begun', ['version' => $version]);

        return $this->index($request, $server);
    }

    /** The version before. */
    public function back(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'version', 'file.delete', ...self::WRITE);
        $this->off($server);
        $change = $this->alone($server, function () use ($request, $server): Change {
            throw_if(Change::query()->where('server_id', $server->id)->where('state', 'halted')->exists(), new Refused('halted'));
            $last = $this->returnable($server, new ServerFiles($server)) ?? throw new Refused('no_way_back', 404);
            $last->forceFill(['state' => 'running', 'step' => 'back', 'tries' => 0, 'beat' => time(), 'why' => null, 'user_id' => $request->user()->id])->save();

            return $last;
        });
        Work::dispatch($change->id);

        return $this->index($request, $server);
    }
}
