<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class OverviewController extends Controller
{
    use Guards;

    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['fits' => Place::fits($server)]);
    }

    public function overview(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'view');
        $user = $request->user();
        $files = new ServerFiles($server);
        $console = new Console($server);
        $state = $console->state();
        $reads = array_all(self::READ, fn (string $right): bool => $user->can($right, $server));
        $path = $place->save();
        $data = ['state' => $state, 'reads' => $reads, 'asks' => $user->can('control.console', $server), 'most' => (int) $place->bound->value('set.max_players'), 'save' => $path === null ? null : ['name' => substr(basename($path), 0, -4)],
            'version' => null, 'problems' => [], 'plans' => Plan::shown($server), 'change' => Change::query()->where('server_id', $server->id)->whereIn('state', ['running', 'halted'])->latest('id')->first()?->shown()];
        if ($reads) {
            $data['version'] = Program::version($files);
            $about = null;
            if ($path !== null && ($size = $files->size($path)) !== null) {
                $about = (new Saves($files, $place, $console))->about($path);
                $data['save'] += ['size' => $size, 'changed' => $files->in(ServerFiles::above($path))[basename($path)]['changed'], 'version' => $about['version'] ?? null, 'mods' => isset($about['mods']) ? count(Saves::added($about['mods'])) : null];
            }
            // While a change is under way half of it is there and half is not: nothing to complain about.
            $data['problems'] = $data['change'] === null ? Checks::find($place, $files, $state, $about, $data['version'], $user->can('control.console', $server) ? $console->shown() : []) : [];
        }

        return new JsonResponse($data);
    }

    /** The newest work on this server, only from our own table: the page asks every few seconds while something is under way. */
    public function now(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return new JsonResponse(['change' => Change::query()->where('server_id', $server->id)->latest('id')->first()?->shown()]);
    }

    /** factorio.com is asked apart, so that the page never waits for it. */
    public function newest(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $all = Releases::all();

        return new JsonResponse(['stable' => $all['stable'] ?? null, 'experimental' => $all['experimental'] ?? null]);
    }

    public function online(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'control.console');
        $console = new Console($server);
        if ($console->state() !== 'running') {
            return new JsonResponse(['running' => false, 'online' => null]);
        }

        return new JsonResponse(['running' => true, 'online' => $console->ask('/players online', Ask::online(...))]);
    }

    /** How old the map is and how far the enemies have come, in the game's own words. */
    public function world(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'control.console');
        $console = new Console($server);
        if ($console->state() !== 'running') {
            return new JsonResponse(['running' => false, 'time' => null, 'evolution' => null]);
        }

        return new JsonResponse(['running' => true, 'time' => $console->ask('/time', Ask::time(...), 3), 'evolution' => $console->ask('/evolution', Ask::evolution(...), 3)]);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'restart', 'control.console');
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline'));
        throw_if((new Saves(new ServerFiles($server), $place, $console))->write() === null, new Refused('not_saved'));
        $this->log($server, 'saved');

        return new JsonResponse(null, 204);
    }

    public function say(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'players', 'control.console');
        $data = $request->validate(['text' => ['required', 'string', 'max:200']]);
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline'));
        $console->say(Say::broadcast($data['text']));
        $this->log($server, 'said', ['text' => Say::line($data['text'])]);

        return new JsonResponse(null, 204);
    }

    /** Work that stopped half way goes on from where it stood. */
    public function resume(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $change = Change::query()->where('server_id', $server->id)->where('state', 'halted')->latest('id')->first() ?? throw new Refused('gone', 404);
        abort_unless(array_all(Work::RIGHTS[$change->kind], fn (string $right): bool => $request->user()->can($right, $server)), 403);
        throw_unless((new Console($server))->state() === 'offline', new Refused('running'));
        $this->alone($server, fn () => $change->forceFill(['state' => 'running', 'tries' => 0, 'beat' => time(), 'why' => $change->step === 'back' && $change->why !== 'running' ? $change->why : null])->save());
        Work::dispatch($change->id);

        return new JsonResponse(['change' => $change->shown()]);
    }

    // What is planned

    public function plans(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart');

        return new JsonResponse(['plans' => Plan::shown($server), 'can' => array_values(array_filter(Plan::KINDS, fn (string $what): bool => Watch::may($request->user(), $server, $what))), 'most' => Plan::MOST, 'state' => (new Console($server))->state()]);
    }

    public function plan(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart');
        $data = $request->validate(['id' => ['nullable', 'integer'], 'what' => ['required', 'in:'.implode(',', Plan::KINDS)], 'minutes' => ['nullable', 'integer', 'between:0,1440'], 'clock' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/D'],
            'days' => ['required_with:clock', 'nullable', 'string', 'regex:/^(?!.*(.).*\1)[1-7]{1,7}$/D'], 'zone' => ['required_with:clock', 'nullable', 'timezone:all_with_bc'], 'message' => ['required_if:what,message', 'nullable', 'string', 'max:200']]);
        abort_unless(Watch::may($request->user(), $server, $data['what']), 403);
        $clock = $data['clock'] ?? null;
        throw_if($clock === null && ! isset($data['minutes']), new Refused('value', 422));
        throw_if($clock === null && $data['what'] !== 'copy' && (new Console($server))->state() !== 'running', new Refused('offline'));
        isset($data['message']) && Say::broadcast($data['message']);
        $at = $clock === null ? time() + 60 * (int) $data['minutes'] : Plan::next($clock, $data['days'], $data['zone'], time());
        $plan = isset($data['id']) ? Plan::query()->where('server_id', $server->id)->find($data['id']) ?? throw new Refused('gone', 404) : new Plan(['server_id' => $server->id]);
        throw_if(! $plan->exists && Plan::query()->where('server_id', $server->id)->count() >= Plan::MOST, new Refused('plans_full', 409, ['most' => Plan::MOST]));
        $plan->forceFill(['user_id' => $request->user()->id, 'at' => $at, 'what' => $data['what'], 'clock' => $clock, 'days' => $clock === null ? null : $data['days'], 'zone' => $clock === null ? null : $data['zone'], 'message' => $data['message'] ?? null, 'said' => Plan::past($at), 'note' => null])->save();
        if ($clock === null) {
            $data['what'] === 'restart' && Zrzur::event('restart_coming', $server, ['server' => $server->name, 'minutes' => (int) $data['minutes']], url("/server/$server->uuidShort/factorio"));
            // The first warning, or what is wanted now, at once and not at the next full minute.
            Check::dispatch($plan->id);
        }
        $this->log($server, 'planned', ['what' => $data['what'], 'when' => $clock === null ? gmdate('Y-m-d H:i', $at).' UTC' : "$clock $data[zone]"]);

        return $this->plans($request, $server);
    }

    public function calm(Request $request, Server $server, string $id): JsonResponse
    {
        $this->may($request, $server, 'restart', 'control.console');
        abort_unless(preg_match('/^\d{1,18}$/D', $id) === 1, 404);
        $plan = Plan::query()->where('server_id', $server->id)->find((int) $id) ?? throw new Refused('gone', 404);
        // Once the first warning was given it is also said that it does not come.
        $told = $plan->at !== null && $plan->what === 'restart' && $plan->at - time() <= 60 * max(Plan::WARNINGS);
        // In one step, so that the worker about to restart sees it or has already claimed it.
        if (Plan::query()->whereKey($plan->id)->where('at', $plan->at)->delete() === 1) {
            $console = new Console($server);
            $told && rescue(fn () => $console->state() === 'running' && $console->say(Say::broadcast(Watch::words('game.called_off', $request->user()->language))));
            $this->log($server, 'planned_off', ['what' => $plan->what]);
        }

        return $this->plans($request, $server);
    }
}
