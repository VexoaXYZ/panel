<?php

namespace App\Support\Health;

use App\Models\Activity;
use App\Models\Machine;
use App\Support\Deploys\ServiceLabels;
use App\Support\Monitors\MonitorAlerts;
use Illuminate\Support\Facades\Cache;

final class DaemonAlerts
{
    public function __construct(private readonly MonitorAlerts $alerts) {}

    /** @param  list<array<string, mixed>>  $events */
    public function send(Machine $machine, array $events): void
    {
        foreach ($events as $event) {
            $data = $event['data'] ?? null;
            if (! is_array($data)) {
                continue;
            }

            match ($event['kind']) {
                'certificate_expiring' => $this->certificate($machine, $data['path'] ?? null, $data['not_after'] ?? null, $data['leaf_sha256'] ?? null),
                'oom_kill' => $this->oom($machine, $event['service'] ?? null, $data['finished_at'] ?? null, $data['name'] ?? null),
                default => null,
            };
        }
    }

    private function certificate(Machine $machine, mixed $path, mixed $expiry, mixed $leaf): void
    {
        if (! is_string($path) || ! str_starts_with($path, '/') || strlen($path) > 4096 || preg_match('/[[:cntrl:]]/', $path)
            || ! is_string($expiry) || ! preg_match('/^[1-9][0-9]{0,11}$/D', $expiry)) {
            return;
        }

        $seconds = (int) $expiry - now()->getTimestamp();
        if ($seconds > 14 * 86400) {
            return;
        }

        $expired = $seconds <= 0;
        $days = max(0, (int) ceil($seconds / 86400));
        $severity = $expired ? 'critical' : 'warning';
        // A retry is quiet, but crossing the expiry time is a new problem.
        $cacheKey = is_string($leaf) && preg_match('/^[a-f0-9]{64}$/D', $leaf)
            ? "cert:{$machine->id}:{$leaf}:{$severity}"
            : "cert:{$machine->id}:{$expiry}:{$severity}:".hash('sha256', $path);
        if (! Cache::add($cacheKey, true, now()->addDay())) {
            return;
        }

        $name = $path;
        foreach ($machine->inventory['certificates'] ?? [] as $candidate) {
            if (($candidate['path'] ?? null) === $path) {
                $name = ($candidate['names'][0] ?? '') ?: $path;
                break;
            }
        }
        $status = match ($days) {
            0 => 'has expired',
            1 => 'expires within 24 hours',
            default => "expires in {$days} days",
        };
        $meta = ['path' => $path, 'not_after' => (int) $expiry, 'days' => $days, 'expired' => $expired, 'severity' => $severity];
        Activity::system($machine->workspace_id, 'machine.certificate_expiring', $name, $machine, $meta);
        $this->alerts->notify($machine->workspace, 'certificate.expiring', "The certificate for {$name} on {$machine->name} {$status}", [
            $path, 'Check certificate renewal.',
        ], $machine->workspace->url('/machines/'.$machine->id), true, 'Open the machine', [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'certificate' => $meta,
        ]);
    }

    private function oom(Machine $machine, mixed $key, mixed $finished, mixed $eventName): void
    {
        if (! is_string($key) || ! preg_match('/^docker:[a-zA-Z0-9_.-]{1,255}$/D', $key)
            || ! is_string($finished) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,9})?(?:Z|[+-]\d\d:\d\d)$/D', $finished)) {
            return;
        }

        $date = date_parse($finished);
        if ($date['error_count'] || $date['warning_count'] || ! Cache::add("oom:{$machine->id}:".hash('sha256', $key.':'.$finished), true, now()->addDay())) {
            return;
        }

        $name = is_string($eventName) && preg_match('/^[a-zA-Z0-9_.-]{1,255}$/D', $eventName) ? $eventName : $key;
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (($service['key'] ?? null) === $key) {
                $name = ServiceLabels::display($machine, $service) ?: $key;
                break;
            }
        }
        Activity::system($machine->workspace_id, 'service.oom_kill', $name, $machine, ['key' => $key, 'finished_at' => $finished]);
        $this->alerts->notify($machine->workspace, 'service.oom_kill', "{$name} ran out of memory on {$machine->name}", [
            'The system killed the container. Check its memory limit and the machine’s memory usage.',
        ], $machine->workspace->url('/machines/'.$machine->id.'/services/'.$key), true, 'Open the service', [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'service' => ['key' => $key, 'name' => $name],
        ]);
    }
}
