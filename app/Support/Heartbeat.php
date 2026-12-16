<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

enum Heartbeat: string
{
    case Scheduler = 'system:scheduler-heartbeat';
    case Worker = 'system:worker-heartbeat';

    public function record(): void
    {
        Cache::forever($this->value, now()->timestamp);
    }

    /** @return array{ok: bool, last_run: string|null} */
    public function status(): array
    {
        $beat = rescue(fn () => Cache::get($this->value), null, false);

        return [
            'ok' => is_numeric($beat) && (int) $beat > now()->subMinutes(3)->timestamp,
            'last_run' => is_numeric($beat) ? now()->setTimestamp((int) $beat)->toIso8601String() : null,
        ];
    }

    public static function needsWorker(): bool
    {
        return in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true);
    }
}
