<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

/** Fetches the list of the mod portal, once a day and only when somebody searches. */
final class Index implements ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    public int $timeout = 300;

    public string $queue = 'standard';

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $lock = Cache::lock('factorio:index', 310);
        if ($lock->get()) {
            try {
                Portal::index();
            } finally {
                $lock->release();
            }
        }
    }
}
