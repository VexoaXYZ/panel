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
            'ok' => is_numeric($beat) && (int) $beat > now()->subMinutes($this->window())->timestamp,
            'last_run' => is_numeric($beat) ? now()->setTimestamp((int) $beat)->toIso8601String() : null,
        ];
    }

    private function window(): int
    {
        // A lone worker can spend 30 minutes in DeleteLogLines or ClearMachineData.
        return $this === self::Worker ? 45 : 3;
    }

    public function startMonitoring(): void
    {
        Cache::add($this->value.':started', now()->timestamp);
    }

    /** @return array{ok: bool, last_run: string|null}|null */
    public function monitoredStatus(): ?array
    {
        $status = $this->status();
        if ($status['ok']) {
            return $status;
        }

        // The web entrypoint touches this shared file on every restart. A cached
        // heartbeat can predate that restart, and PHP boots on every request.
        $started = @filemtime(storage_path('framework/panel-started')) ?: 0;
        if ($this === self::Worker && $status['last_run'] === null) {
            $started = Cache::get($this->value.':started', now()->timestamp);
        }

        return $started > now()->subMinutes($this->window())->timestamp ? null : $status;
    }
}
