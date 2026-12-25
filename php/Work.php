<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** Does the steps of a change, one after the other, and gives itself out again while the node is still fetching. */
final class Work implements ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    /** Unpacking some hundred megabytes on a slow disk takes its time; the node answers only when it is done. */
    public int $timeout = 400;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $change) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        // The queue hands a long job out a second time after a while; the lock sends that one away.
        $lock = Cache::lock('factorio:work:'.$this->change, 410);
        if (! $lock->get()) {
            return;
        }
        $wait = null;
        try {
            for ($step = 0; $step < 8; $step++) {
                $change = Change::query()->find($this->change);
                if ($change === null || $change->state !== 'running') {
                    return;
                }
                $wait = $this->one($change);
                if ($wait !== 0) {
                    break;
                }
            }
        } finally {
            $lock->release();
        }
        if ($wait !== null) {
            $job = new self($this->change);
            $job->delay = $wait;
            dispatch($job);
        }
    }

    private function one(Change $change): ?int
    {
        // Counted before the work: a step that kills its worker is not tried for ever. Waiting for the download is not a try.
        $change->forceFill(['tries' => $change->tries + (in_array($change->step, Change::WAITS, true) ? 0 : 1), 'beat' => time()])->save();
        try {
            throw_if($change->tries > 3, new Refused('stuck'));

            // Who began it may have lost the right while it waited, or the server was closed for it. The way back is always open.
            throw_if($change->step !== 'back' && ! self::still($change), new Refused('rights'));

            return Task::for($change)->step();
        } catch (Throwable $problem) {
            $why = $problem instanceof Refused ? $problem->getMessage() : ($problem instanceof DisplayException ? 'held' : 'node');
            $problem instanceof Refused || logger()->warning('factorio: work on a server stopped', ['change' => $change->id, 'kind' => $change->kind, 'step' => $change->step, 'problem' => $problem->getMessage()]);
            // The program is not exchanged under a running game: that waits for a person. Everything else is put back.
            if ($change->step === 'back' || $why === 'running' && $change->kind === 'version') {
                $change->forceFill(['state' => 'halted', 'why' => $why])->save();

                return null;
            }
            $change->remember(['about' => $problem instanceof Refused ? $problem->about : []]);
            $change->forceFill(['step' => 'back', 'why' => $why, 'tries' => 0])->save();

            return 0;
        }
    }

    /** The rights each kind of work was begun with. */
    public const array RIGHTS = ['version' => ['ext.factorio.version', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete'], 'mods' => ['ext.factorio.mods', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete'],
        'map' => ['ext.factorio.map', 'control.start', 'control.stop', 'file.read', 'file.read-content', 'file.create', 'file.update'], 'preview' => ['ext.factorio.map', 'control.start', 'control.stop', 'file.read', 'file.read-content', 'file.create', 'file.update']];

    private static function still(Change $change): bool
    {
        $server = Server::query()->find($change->server_id);
        $user = User::query()->find($change->user_id);

        // Suspended, being installed again or on its way to another node: then its files are not for us to move.
        return $server !== null && $user !== null && $server->status === null && ! $server->isSuspended() && $server->transfer === null && Allowed::open($server) && (! in_array($change->kind, ['version', 'mods'], true) || Allowed::limit($server, $change->kind, true) !== false)
            && array_all(self::RIGHTS[$change->kind], fn (string $right): bool => $user->can($right, $server));
    }
}
