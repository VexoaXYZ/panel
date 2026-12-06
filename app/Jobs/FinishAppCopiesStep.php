<?php

namespace App\Jobs;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Deploys\AppNodes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Moves an app's copies elsewhere on after a daemon job finished, when the
 * gateway couldn't have the app's lock straight away: the gateway never
 * waits on it, and the step isn't left for checkNodes() to find stuck.
 */
class FinishAppCopiesStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $jobId, public int $entryId, public string $app) {}

    public function handle(AppNodes $nodes): void
    {
        $job = DaemonJob::query()->find($this->jobId);
        $entry = Machine::query()->find($this->entryId);
        if ($job !== null && $entry !== null) {
            $nodes->jobFinishedFor($job, $entry, $this->app);
        }
    }
}
