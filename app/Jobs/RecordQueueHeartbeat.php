<?php

namespace App\Jobs;

use App\Support\Heartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;

class RecordQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Let the scheduler retry if the pending job is lost or the queue is cleared.
    public int $uniqueFor = 86400;

    public function handle(): void
    {
        Heartbeat::Worker->record();
    }
}
