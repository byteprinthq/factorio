<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Activity\ActivityLogService;

/** What every route needs: is this our game, may this person do it, one change at a time, a line in the activity log. */
trait Guards
{
    private const array READ = ['file.read', 'file.read-content'];

    private const array WRITE = ['file.read', 'file.read-content', 'file.create', 'file.update'];

    private function may(Request $request, Server $server, string $ours, string ...$panel): Place
    {
        // Plans refuses the addresses of a closed extension by itself; this is asked once more, so that nothing here hangs on it alone.
        abort_unless(Allowed::open($server), 403);
        foreach (["ext.factorio.$ours", ...$panel] as $right) {
            abort_unless($request->user()->can($right, $server), 403);
        }

        return Place::of($server);
    }

    /** @param array<string, mixed> $about */
    private function log(Server $server, string $what, array $about = []): void
    {
        app(ActivityLogService::class)->event("server:factorio.$what")->subject($server)->property($about)->log();
    }

    /** One change to the files of a server at a time, and none while another version is being put in. */
    private function alone(Server $server, \Closure $work): mixed
    {
        $lock = Cache::lock('factorio:files:'.$server->id, 120);
        throw_unless($lock->get(), new Refused('busy'));
        try {
            throw_if(Change::runs($server), new Refused('changing'));

            return $work();
        } finally {
            $lock->release();
        }
    }

    /** For what the running game has in its hands. */
    private function off(Server $server): void
    {
        throw_unless((new Console($server))->state() === 'offline', new Refused('running'));
    }
}
