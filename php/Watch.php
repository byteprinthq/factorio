<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** Every minute: warns in the game, does what is planned when it is time, and picks up work that lost its worker. */
final class Watch
{
    /** Runs inside the scheduler: only asks what there is to do and hands it to the queue. */
    public static function tick(): void
    {
        try {
            foreach (Plan::query()->where('at', '<=', time() + 60 * (max(Plan::WARNINGS) + 1))->orderBy('at')->limit(200)->pluck('id') as $id) {
                Check::dispatch((int) $id);
            }
            foreach (Change::query()->where('state', 'running')->where('beat', '<', time() - Change::QUIET)->limit(50)->pluck('id') as $id) {
                Work::dispatch((int) $id);
            }
        } catch (Throwable $problem) {
            // During an update or a removal the tables can be missing.
            logger()->warning('factorio: the minute could not be looked at', ['problem' => $problem->getMessage()]);
        }
    }

    public static function one(Plan $plan): void
    {
        $server = Server::query()->find($plan->server_id);
        if ($server === null || $plan->at === null || $server->isSuspended() || $server->status !== null || $server->transfer !== null) {
            return;
        }
        $user = $plan->user();
        // What the person may no longer do by hand does not happen for them by itself either.
        if ($user === null || ! self::may($user, $server, $plan->what) || ! Place::fits($server)) {
            Plan::query()->whereKey($plan->id)->update(['at' => null, 'said' => null, 'note' => 'rights']);

            return;
        }
        $console = new Console($server);
        $at = (int) $plan->at;
        $left = $at - time();
        $running = $console->state() === 'running';
        $closed = ! Allowed::open($server);
        if ($left > 20) {
            $minutes = (int) ceil($left / 60);
            $said = $plan->said ?? [];
            $now = array_values(array_filter(Plan::WARNINGS, fn (int $one): bool => $minutes <= $one && ! in_array($one, $said, true)));
            // Asked again just before speaking: what was called off a moment ago is not announced.
            if ($plan->what === 'restart' && $now !== [] && $running && ! $closed && Plan::query()->whereKey($plan->id)->where('at', $at)->exists()) {
                $console->say(self::warning($plan->message, $minutes, $user->language));
                Plan::query()->whereKey($plan->id)->where('at', $at)->update(['said' => json_encode([...$said, ...$now])]);
            }

            return;
        }
        // Closed for this server by the owner of the panel: nothing happens, and what comes again waits for its next time.
        if ($closed) {
            self::claim($plan, $at, 'closed');

            return;
        }
        $late = $left < -900;
        // Another work is going on at this server: a little later is better than in the middle of it.
        if (! $late && (Change::runs($server) || Planned::working($server->id))) {
            return;
        }
        // A copy can also be made of a server that is off; everything else needs the game.
        $can = ! $late && ($running || $plan->what === 'copy');
        // The last question, right before it happens, and the answer is taken in the same step.
        if (! self::claim($plan, $at, $can ? null : 'skipped')) {
            return;
        }
        if (! $can) {
            // A server that is off stays off, and a restart the panel slept through is not made hours later.
            $plan->clock === null && $plan->what === 'restart' && self::failed($server, $user);

            return;
        }
        try {
            self::{$plan->what}($plan, $server, $user, $console);
        } catch (Throwable $problem) {
            logger()->warning('factorio: something planned did not work', ['server' => $server->uuid, 'what' => $plan->what, 'problem' => $problem->getMessage()]);
            Plan::query()->whereKey($plan->id)->update(['note' => $problem instanceof Refused && $problem->getMessage() === 'disk_full' ? 'disk_full' : 'failed']);
            $plan->what === 'restart' && self::failed($server, $user);

            return;
        }
        // What came once is over; the list keeps only what is still to come or went wrong.
        $plan->clock === null && Plan::query()->whereKey($plan->id)->whereNull('at')->delete();
        Activity::event('server:factorio.planned_'.$plan->what)->subject($server)->actor($user)->log();
    }

    private static function restart(Plan $plan, Server $server, User $user, Console $console): void
    {
        // The game writes its save when it is stopped, too; this one is there even if that takes too long for the node.
        (new Saves(new ServerFiles($server), Place::of($server), $console))->write(20);
        app(SendsServerPower::class)->send($server, 'restart');
    }

    private static function save(Plan $plan, Server $server, User $user, Console $console): void
    {
        throw_if((new Saves(new ServerFiles($server), Place::of($server), $console))->write(25) === null, new Refused('not_saved'));
    }

    private static function copy(Plan $plan, Server $server, User $user, Console $console): void
    {
        $place = Place::of($server);
        $path = $place->save() ?? throw new Refused('no_save');
        $lock = Cache::lock('factorio:files:'.$server->id, 120);
        throw_unless($lock->get(), new Refused('busy'));
        try {
            $saves = new Saves(new ServerFiles($server), $place, $console);
            $saves->keep(substr($path, 0, -4), 'plan', $user->username);
            $saves->tidy(SavesController::kept());
        } finally {
            $lock->release();
        }
    }

    private static function message(Plan $plan, Server $server, User $user, Console $console): void
    {
        $console->say(Say::broadcast((string) $plan->message));
    }

    /** What somebody needs for what is planned, in the panel and in this extension. */
    public static function may(User $user, Server $server, string $what): bool
    {
        $rights = ['ext.factorio.restart', ...match ($what) {
            'restart' => ['control.console', 'control.restart'], 'copy' => ['control.console', 'ext.factorio.saves', 'file.read', 'file.read-content', 'file.create', 'file.update'], default => ['control.console']
        }];

        return array_all($rights, fn (string $right): bool => $user->can($right, $server));
    }

    public static function warning(?string $message, int $minutes, ?string $language): string
    {
        return Say::broadcast(self::words('game.restart', $language, ['minutes' => $minutes]).' '.trim((string) $message));
    }

    /** Words of this extension in the language of one person: what the players read. */
    public static function words(string $key, ?string $language, array $with = []): string
    {
        return (string) trans("ext-factorio::ui.$key", $with, $language ?: 'en');
    }

    private static function failed(Server $server, User $user): void
    {
        $words = ['server' => $server->name];
        $url = url("/server/$server->uuidShort/factorio");
        Zrzur::event('restart_failed', $server, $words, $url);
        Zrzur::person($user, 'restart_failed', $words, $url);
    }

    /** Takes it off the list, if it is still the one that was read; what comes again gets its next time. */
    private static function claim(Plan $plan, int $at, ?string $note): bool
    {
        $next = $plan->clock === null ? null : Plan::next($plan->clock, $plan->days ?: '1234567', $plan->zone ?: 'UTC', max($at, time()));

        return Plan::query()->whereKey($plan->id)->where('at', $at)->update(['at' => $next, 'said' => $next === null ? null : '[]', 'note' => $note]) === 1;
    }
}
