<?php

namespace App\Support\Deploys;

use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Support\Backups\BackupRunner;
use App\Support\DaemonJobQueue;
use App\Support\Imports\Dokploy\DokployHandoff;
use RuntimeException;

final class AppVersions
{
    public const int KEPT = 5;

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /** @return list<array{job: DaemonJob, commit: string, live: bool, restore: list<array{service: string, snapshot: string}>, dataAt: string|null}> */
    public static function for(Machine $machine, string $app): array
    {
        // A Dokploy handoff's one-off steps aren't versions of anything: going back to one (the stop) would stop Traefik.
        if (DokployHandoff::isStep($machine, $app)) {
            return [];
        }
        $deploys = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $app)
            ->where('state', 'succeeded')
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->filter(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null) && filled($job->command['job']['commit'] ?? null))
            ->values();
        $live = AppReleases::live($machine)[$app] ?? null;

        $versions = [];
        foreach ($deploys as $index => $job) {
            $commit = (string) $job->command['job']['commit'];
            if (collect($versions)->contains(fn (array $v) => $v['commit'] === $commit)) {
                continue;
            }
            if (count($versions) >= self::KEPT) {
                break;
            }

            $next = $deploys->slice(0, $index)->last();
            // A Compose app goes back by deploying again, which can't put its data back.
            $restore = $next === null || self::isCompose($job) ? [] : self::keptSnapshots($machine, $next, $commit);

            $versions[] = [
                'job' => $job,
                'commit' => $commit,
                'live' => $live !== null && str_starts_with($commit, $live),
                'restore' => $restore,
                'dataAt' => $restore === [] ? null : $next->created_at?->toIso8601String(),
            ];
        }

        return $versions;
    }

    private static function isCompose(DaemonJob $deploy): bool
    {
        return filled($deploy->command['job']['compose_file'] ?? null);
    }

    /** @return list<array{service: string, snapshot: string}> */
    private static function keptSnapshots(Machine $machine, DaemonJob $deploy, string $commit): array
    {
        $also = (array) ($deploy->command['job']['snapshot_also'] ?? []);
        $snapshots = $deploy->result['pre_deploy_snapshots'] ?? [];
        $taken = collect(is_array($snapshots) ? $snapshots : [])
            ->filter(fn ($s) => is_array($s) && is_string($s['service'] ?? null) && is_string($s['snapshot'] ?? null))
            ->filter(fn (array $s) => str_ends_with((string) ($s['name'] ?? ''), '-'.substr($commit, 0, 12))
                || in_array($s['service'], $also, true));

        $restore = [];
        foreach ($taken as $snapshot) {
            $row = Backup::query()->where('machine_id', $machine->id)->where('trigger', 'pre-deploy')
                ->where('service', $snapshot['service'])->where('snapshot', $snapshot['snapshot'])->first();
            if ($row === null || ! in_array($row->id, BackupRunner::keptOnMachine($machine, $row->service, true), true)) {
                return [];
            }
            $restore[] = ['service' => BackupRunner::currentKey($row), 'snapshot' => $snapshot['snapshot']];
        }

        return $restore;
    }

    /** @throws RuntimeException */
    public function rollback(Machine $machine, User $user, string $app, string $commit, bool $withData): DaemonJob
    {
        if (DokployHandoff::isStep($machine, $app)) {
            throw new RuntimeException('This step belongs to a Dokploy import’s handoff. Use Hand over ports or Hand back on the import instead.');
        }
        $version = collect(self::for($machine, $app))->first(fn (array $v) => $v['commit'] === $commit);

        $reason = match (true) {
            $version === null => 'That version isn’t kept on '.$machine->name.' any more. It keeps the last '.self::KEPT.'.',
            $version['live'] => 'That version is already live.',
            $withData && self::isCompose($version['job']) => 'A Compose app rolls back its code only. Restore a backup to put its data back.',
            $withData && $version['restore'] === [] => 'There’s no snapshot of its data to put back. Roll back the code only, or restore a backup.',
            default => $this->queue->unavailable($machine, 'rollback'),
        };
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        // A Compose stack keeps no old containers to start again, so going
        // back means deploying that version again, as it was deployed then.
        if (self::isCompose($version['job'])) {
            return $this->queue->deploy($machine, $user, $version['job']->command['job']);
        }

        // Each restore takes a snapshot first and prunes, so it's sent the
        // number of backups to keep, as a restore on its own is.
        return $this->queue->queue($machine, $user, 'rollback', [
            'type' => 'rollback',
            'service' => $app,
            'release' => $commit,
            'restore' => $withData ? $version['restore'] : [],
            ...($withData ? BackupRunner::keepFor($machine) : []),
        ], $app, 1800);
    }
}
