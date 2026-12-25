<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** What one server's minute needs: the questions to the node, in the queue. */
final class Check implements ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    public int $timeout = 58;

    public string $queue = 'standard';

    public function __construct(private readonly int $plan) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $lock = Cache::lock('factorio:plan:'.$this->plan, 55);
        if (! $lock->get()) {
            return;
        }
        try {
            // Read now, not when it was put into the queue.
            $plan = Plan::query()->find($this->plan);
            $plan === null || Watch::one($plan);
        } catch (Throwable $problem) {
            // A node that is away is not a fault of this extension.
            logger()->warning('factorio: a server could not be looked at', ['plan' => $this->plan, 'problem' => $problem->getMessage()]);
        } finally {
            $lock->release();
        }
    }
}
