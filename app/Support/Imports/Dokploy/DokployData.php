<?php

namespace App\Support\Imports\Dokploy;

use App\Mcp\Tools\Service\ServiceView;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Support\DaemonFacts;
use App\Support\DaemonJobQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copies a moved database's data from Dokploy's copy into ServerOS's: the
 * dump runs in Dokploy's container (adopted first, which changes nothing
 * about it) and goes straight into the ServerOS one over the Docker bridge,
 * then the rows of every table are counted on both sides. It replaces what
 * the ServerOS copy holds, so it can run again, and should, right before
 * the domains switch: Dokploy keeps taking writes until then.
 *
 * @phpstan-import-type Service from DokploySnapshot
 */
final class DokployData
{
    /** Dokploy's kinds whose data copies, and how. Redis is a cache here and starts empty. */
    public const ENGINES = ['postgres', 'mysql', 'mariadb', 'mongo'];

    private const TIMEOUT = 3600;

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * Starts copying every moved database's data that isn't copying already.
     * Returns how many it started.
     */
    public function start(Import $import, User $user): int
    {
        $machine = $import->machine;
        if ($machine === null || $import->snapshot === null) {
            throw new RuntimeException('That import has nothing moved to copy into.');
        }
        // Once the domains are on ServerOS, its copies take the writes: copying would overwrite them.
        if (DokploySwitch::live($import)) {
            throw new RuntimeException(self::switchedWhy($import));
        }
        // The copy's logins reach the container as settings, which older daemons can't take.
        if (! DaemonJobQueue::canExecEnv($machine)) {
            throw new RuntimeException(__(':machine’s daemon is too old to copy data. It updates itself, or run “sudo serverosd update” on the machine.', ['machine' => $machine->name]));
        }
        $services = self::services($import->snapshot);
        $started = 0;
        foreach ($import->items()->where('state', ImportItem::DONE)->whereNotNull('service')->orderBy('id')->get() as $item) {
            [$kind] = explode(':', $item->key, 2);
            $service = $services[$item->key] ?? null;
            if ($service === null || ! isset(DokployMove::DATABASES[$kind])) {
                continue;
            }
            if (! $this->claim($import, $item)) {
                continue;
            }
            $item->refresh();
            if (! in_array($kind, self::ENGINES, true)) {
                $item->forceFill(['data_state' => 'skipped', 'data_note' => __('Redis starts empty: it’s a cache. Copy it yourself if it holds more.')])->save();

                continue;
            }
            $source = self::container($machine, $service['appName']);
            if ($source === null) {
                $item->forceFill(['data_state' => 'failed', 'data_note' => __('Dokploy’s :name isn’t running on :machine, so there’s nothing to copy from.', ['name' => $service['name'], 'machine' => $machine->name])])->save();

                continue;
            }
            try {
                if (($source['details']['managed'] ?? null) === 'true') {
                    $this->copy($item, $user, $machine, (string) $source['key'], $service);
                } else {
                    $job = $this->queue->queue($machine, $user, 'adopt', ['type' => 'adopt', 'service' => (string) $source['key'], 'dry_run' => false], (string) $source['key']);
                    $item->forceFill(['data_state' => 'adopting', 'data_job_id' => $job->id, 'data_note' => null])->save();
                    $this->settle($job);
                }
                $started++;
            } catch (RuntimeException $e) {
                $item->forceFill(['data_state' => 'failed', 'data_note' => mb_substr($e->getMessage(), 0, 1000)])->save();
            }
        }

        return $started;
    }

    /**
     * A copy's job finished: the adopt that lets it run in Dokploy's
     * container (then the copy starts), or the copy itself.
     */
    public function jobFinished(DaemonJob $job): void
    {
        if (! in_array($job->kind, ['adopt', 'service_exec'], true)) {
            return;
        }
        $item = ImportItem::query()->where('data_job_id', $job->id)->with('import.machine')->first();
        if ($item === null || ! in_array($item->data_state, ['adopting', 'copying'], true)) {
            return;
        }
        $output = ServiceView::output($job);

        $why = fn (string $fallback) => is_string($job->error['message'] ?? null) ? $job->error['message'] : $fallback;
        if ($job->kind === 'adopt') {
            $service = self::services($item->import->snapshot ?? [])[$item->key] ?? null;
            $user = $job->user ?? $item->import->user;
            if ($job->state !== 'succeeded' || $service === null || $user === null || $item->import->machine === null) {
                $this->record($item, $job, ['data_state' => 'failed', 'data_note' => mb_substr($why(__('ServerOS couldn’t take over Dokploy’s container to copy from it.')), 0, 1000)]);

                return;
            }
            // Taken off the adopt first: a copy started again since keeps its own job.
            if (! $this->record($item, $job, ['data_job_id' => null])) {
                return;
            }
            try {
                $this->copy($item, $user, $item->import->machine, (string) $job->service, $service);
            } catch (RuntimeException $e) {
                $this->fail($item, $e->getMessage());
            }

            return;
        }

        $code = $job->result['exit_code'] ?? null;
        if ($job->state === 'succeeded' && (int) $code === 0) {
            if ($this->record($item, $job, ['data_state' => 'copied', 'data_note' => end($output) ?: null, 'data_at' => now()])) {
                Activity::system($item->import->workspace_id, 'import.data', $item->service, $item->import->machine, ['note' => $item->data_note]);
            }

            return;
        }
        $this->record($item, $job, ['data_state' => 'failed', 'data_note' => mb_substr($why(implode("\n", array_slice($output, -6)) ?: __('The copy stopped (exit code :code).', ['code' => (string) $code])), 0, 1000)]);
    }

    /**
     * Writes what a job said, only while the item still waits on that job:
     * one whose copy was started again since keeps its new job, however
     * late the old job's word comes.
     *
     * @param  array<string, mixed>  $set
     */
    private function record(ImportItem $item, DaemonJob $job, array $set): bool
    {
        $recorded = ImportItem::query()->whereKey($item->id)->where('data_job_id', $job->id)->where('data_state', $item->data_state)
            ->update([...$set, 'updated_at' => now()]);
        $item->refresh();

        return $recorded === 1;
    }

    /**
     * Runs the copy in Dokploy's container, now ServerOS may.
     *
     * @param  Service  $service
     */
    private function copy(ImportItem $item, User $user, Machine $machine, string $source, array $service): void
    {
        $port = $item->job?->command['job']['port'] ?? null;
        if (! is_int($port)) {
            throw new RuntimeException(__('ServerOS can’t tell which port :name is on. Move it again.', ['name' => (string) $item->service]));
        }
        $env = self::env($service, DaemonFacts::dockerBridge($machine->facts ?? []), $port);
        $job = $this->queue->queue($machine, $user, 'service_exec', [
            'type' => 'service_exec',
            'service' => $source,
            'command' => self::command($service['kind']),
            'timeout_secs' => self::TIMEOUT,
            'env' => (object) $env,
        ], $source, self::TIMEOUT + 60);
        $item->forceFill(['data_state' => 'copying', 'data_job_id' => $job->id, 'data_note' => null])->save();
        $this->settle($job);
    }

    /**
     * A job that finished before the item knew it was its job: the machine
     * reported it in the moment between queueing and saving, when nothing
     * could find the item. Finished, it's handled now.
     */
    private function settle(DaemonJob $job): void
    {
        $job->refresh();
        if (! $job->isActive()) {
            $this->jobFinished($job);
        }
    }

    /**
     * Whether an item said to be adopting or copying isn't: its job is gone,
     * or over without the item hearing. A job the panel stopped waiting for
     * may still run on the machine, so it counts only once its time is up.
     */
    /**
     * Claims a database's copy in one statement, so two copies started at
     * once can't both run. One whose job is over without word reaching the
     * item (stopped, or the machine went quiet) can be claimed again, as it
     * was when found so: a claim moves updated_at on, so a second request at
     * once finds no row. One whose job may still run can't.
     */
    private function claim(Import $import, ImportItem $item): bool
    {
        $stale = self::stale($item);
        $seen = $item->updated_at;

        // Holding the import's row, so a switch can't start between the check and the claim.
        return DB::transaction(function () use ($import, $item, $stale, $seen) {
            $locked = Import::query()->whereKey($import->id)->lockForUpdate()->first();
            if ($locked === null || DokploySwitch::live($locked)) {
                throw new RuntimeException(self::switchedWhy($locked ?? $import));
            }

            return ImportItem::query()->whereKey($item->id)
                ->where(function ($q) use ($item, $stale, $seen) {
                    $q->whereNull('data_state')->orWhereNotIn('data_state', ['adopting', 'copying']);
                    if ($stale && $seen !== null) {
                        $q->orWhere(fn ($q) => $q->where('data_state', $item->data_state)->where('updated_at', $seen)
                            ->where(fn ($q) => $item->data_job_id === null ? $q->whereNull('data_job_id') : $q->where('data_job_id', $item->data_job_id)));
                    }
                })
                ->update(['data_state' => 'copying', 'data_job_id' => null, 'updated_at' => now()]) === 1;
        });
    }

    /** Why there's no copying while the domains switch, or are switched. */
    private static function switchedWhy(Import $import): string
    {
        return in_array($import->switch_state, DokploySwitch::BUSY, true)
            ? __('The domains are switching. Wait for it to finish, then copy.')
            : __('The domains are on ServerOS now, so its databases take the writes. Switch the domains back before copying again.');
    }

    /** Whether any of its databases is copying now, and not just said to be. */
    public static function copying(Import $import): bool
    {
        return $import->items()->whereIn('data_state', ['adopting', 'copying'])->get()
            ->contains(fn (ImportItem $item) => ! self::stale($item));
    }

    private static function stale(ImportItem $item): bool
    {
        if (! in_array($item->data_state, ['adopting', 'copying'], true)) {
            return false;
        }
        $job = $item->data_job_id === null ? null : DaemonJob::query()->find($item->data_job_id);
        if ($job === null) {
            // Claimed but not queued yet: give the request that claimed it time to finish.
            return $item->updated_at === null || $item->updated_at->lt(now()->subMinutes(5));
        }
        if ($job->isActive()) {
            return false;
        }

        return $job->state !== 'cancelled' || ($job->updated_at?->lt(now()->subSeconds(self::TIMEOUT + 60)) ?? true);
    }

    private function fail(ImportItem $item, string $why): void
    {
        $item->forceFill(['data_state' => 'failed', 'data_note' => mb_substr($why, 0, 1000)])->save();
    }

    /**
     * Dokploy's running container for a service, as the machine reported
     * it: a Swarm task, named `<appName>.<slot>.<task>`. Swarm keeps the
     * tasks that exited before it, under the same name.
     *
     * @return array<string, mixed>|null
     */
    public static function container(Machine $machine, string $appName): ?array
    {
        foreach ((array) ($machine->inventory['services'] ?? []) as $found) {
            $name = is_array($found) ? ltrim((string) ($found['name'] ?? ''), '/') : '';
            if (str_starts_with((string) ($found['key'] ?? ''), 'docker:') && ($name === $appName || str_starts_with($name, "{$appName}."))
                && ($found['status'] ?? 'running') === 'running') {
                return $found;
            }
        }

        return null;
    }

    /**
     * The settings the copy runs with: both sides' logins, by name, so they
     * stay out of the command line and the job's log.
     *
     * @param  Service  $service
     * @return array<string, string>
     */
    public static function env(array $service, string $host, int $port): array
    {
        $d = $service['database'];
        $target = ['TARGET_HOST' => $host, 'TARGET_PORT' => (string) $port];

        return match ($service['kind']) {
            'postgres' => $target + [
                'SOURCE_USER' => $d['user'] ?? 'postgres', 'SOURCE_PASSWORD' => $d['password'] ?? '', 'SOURCE_DB' => $d['name'] ?? 'postgres',
                'TARGET_USER' => $d['user'] ?? 'postgres', 'TARGET_PASSWORD' => $d['password'] ?? '', 'TARGET_DB' => $d['name'] ?? 'postgres',
            ],
            'mysql', 'mariadb' => $target + [
                'SOURCE_PASSWORD' => $d['rootPassword'] ?? '', 'SOURCE_DB' => $d['name'] ?? '',
                'TARGET_PASSWORD' => $d['rootPassword'] ?? '', 'TARGET_DB' => $d['name'] ?? '',
            ],
            'mongo' => [
                'SOURCE_URI' => 'mongodb://'.rawurlencode($d['user'] ?? 'mongo').':'.rawurlencode($d['password'] ?? '').'@127.0.0.1:27017/?authSource=admin',
                'TARGET_URI' => 'mongodb://'.rawurlencode($d['user'] ?? 'mongo').':'.rawurlencode($d['password'] ?? '')."@{$host}:{$port}/?authSource=admin",
            ],
            default => throw new RuntimeException("{$service['kind']} data can’t be copied."),
        };
    }

    /**
     * The copy, as a shell script run in Dokploy's container: dump, empty
     * ServerOS's copy (so tables or collections Dokploy no longer has don't
     * stay behind), load, then count the rows of every table on each side,
     * each side listing its own tables, and stop with an error when they
     * differ. Every client writes to a file rather than a pipe, so set -e
     * stops the script when one fails.
     */
    public static function command(string $kind): string
    {
        $tmp = '/tmp/serveros-move';
        $check = [
            "sort {$tmp}-source.raw > {$tmp}-source.txt",
            "sort {$tmp}-target.raw > {$tmp}-target.txt",
            // Plain shell: some database images have no cmp or diff.
            "if [ \"\$(cat {$tmp}-source.txt)\" = \"\$(cat {$tmp}-target.txt)\" ]; then n=\$(wc -l < {$tmp}-source.txt | tr -d ' '); if [ \"\$n\" = 1 ]; then echo 'Rows match in 1 table.'; else echo \"Rows match in \$n tables.\"; fi; else echo 'The row counts differ. In Dokploy:'; cat {$tmp}-source.txt; echo 'In ServerOS:'; cat {$tmp}-target.txt; exit 3; fi",
        ];
        $start = ['set -e', 'umask 077', "trap 'rm -f {$tmp}*' EXIT"];

        return implode("\n", match ($kind) {
            'postgres' => (function () use ($tmp, $start, $check) {
                $source = 'PGPASSWORD="$SOURCE_PASSWORD" psql -v ON_ERROR_STOP=1 -h 127.0.0.1 -U "$SOURCE_USER" -d "$SOURCE_DB"';
                // Warnings only: emptying the copy first notes every table it drops.
                $target = "PGOPTIONS='-c client_min_messages=warning' PGPASSWORD=\"\$TARGET_PASSWORD\" psql -v ON_ERROR_STOP=1 -h \"\$TARGET_HOST\" -p \"\$TARGET_PORT\" -U \"\$TARGET_USER\" -d \"\$TARGET_DB\"";

                return [
                    ...$start,
                    "PGPASSWORD=\"\$SOURCE_PASSWORD\" pg_dump -h 127.0.0.1 -U \"\$SOURCE_USER\" -d \"\$SOURCE_DB\" --no-owner --no-privileges -f {$tmp}.sql",
                    "R=\"select 'drop schema if exists ' || quote_ident(nspname) || ' cascade;' from pg_namespace where nspname not like 'pg\\_%' and nspname <> 'information_schema'\"",
                    "{$target} -tAc \"\$R\" > {$tmp}-reset.sql",
                    "echo 'create schema if not exists public;' >> {$tmp}-reset.sql",
                    "{$target} -q -o /dev/null -f {$tmp}-reset.sql",
                    "{$target} -q -o /dev/null -f {$tmp}.sql",
                    "Q=\"select format('select %L || '' '' || count(*) from %I.%I;', schemaname || '.' || tablename, schemaname, tablename) from pg_tables where schemaname not in ('pg_catalog', 'information_schema') order by 1\"",
                    "{$source} -tAc \"\$Q\" > {$tmp}-qs.sql",
                    "{$target} -tAc \"\$Q\" > {$tmp}-qt.sql",
                    "{$source} -tA -f {$tmp}-qs.sql > {$tmp}-source.raw",
                    "{$target} -tA -f {$tmp}-qt.sql > {$tmp}-target.raw",
                    ...$check,
                ];
            })(),
            'mysql', 'mariadb' => (function () use ($kind, $tmp, $start, $check) {
                [$dump, $client] = $kind === 'mysql' ? ['mysqldump', 'mysql'] : ['mariadb-dump --skip-ssl', 'mariadb --skip-ssl'];
                $source = "MYSQL_PWD=\"\$SOURCE_PASSWORD\" {$client} -h 127.0.0.1 -u root";
                $target = "MYSQL_PWD=\"\$TARGET_PASSWORD\" {$client} -h \"\$TARGET_HOST\" -P \"\$TARGET_PORT\" -u root";
                // A table's name, once as a string and once as an identifier, each escaped its own way.
                $q = "select concat('select ''', replace(table_name, '''', ''''''), ' '', count(*) from `', replace(table_name, '`', '``'), '`;') from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' order by table_name";

                return [
                    ...$start,
                    "MYSQL_PWD=\"\$SOURCE_PASSWORD\" {$dump} -h 127.0.0.1 -u root --single-transaction --no-tablespaces --routines --triggers \"\$SOURCE_DB\" > {$tmp}.sql",
                    "{$target} -e \"drop database if exists \\`\$TARGET_DB\\`; create database \\`\$TARGET_DB\\`\"",
                    "{$target} \"\$TARGET_DB\" < {$tmp}.sql",
                    'Q='.escapeshellarg($q),
                    "{$source} -N -e \"\$Q\" \"\$SOURCE_DB\" > {$tmp}-qs.sql",
                    "{$target} -N -e \"\$Q\" \"\$TARGET_DB\" > {$tmp}-qt.sql",
                    "{$source} -N \"\$SOURCE_DB\" < {$tmp}-qs.sql > {$tmp}-source.raw",
                    "{$target} -N \"\$TARGET_DB\" < {$tmp}-qt.sql > {$tmp}-target.raw",
                    ...$check,
                ];
            })(),
            'mongo' => [
                ...$start,
                // Logins go in files and settings, never on a command line where ps shows them.
                "printf 'uri: %s\\n' \"\$SOURCE_URI\" > {$tmp}-source.yaml",
                "printf 'uri: %s\\n' \"\$TARGET_URI\" > {$tmp}-target.yaml",
                "mongodump --config={$tmp}-source.yaml --archive={$tmp}.archive --quiet",
                "D='const m = new Mongo(process.env.URI); for (const d of m.getDBNames()) { if ([\"admin\", \"config\", \"local\"].includes(d)) continue; m.getDB(d).dropDatabase(); }'",
                'URI="$TARGET_URI" mongosh --nodb --quiet --eval "$D" > /dev/null',
                "mongorestore --config={$tmp}-target.yaml --archive={$tmp}.archive --drop --quiet --nsExclude='admin.*' --nsExclude='config.*' --nsExclude='local.*'",
                "C='const m = new Mongo(process.env.URI); for (const d of m.getDBNames()) { if ([\"admin\", \"config\", \"local\"].includes(d)) continue; for (const c of m.getDB(d).getCollectionNames()) print(d + \".\" + c + \" \" + m.getDB(d).getCollection(c).countDocuments({})); }'",
                "URI=\"\$SOURCE_URI\" mongosh --nodb --quiet --eval \"\$C\" > {$tmp}-source.raw",
                "URI=\"\$TARGET_URI\" mongosh --nodb --quiet --eval \"\$C\" > {$tmp}-target.raw",
                ...$check,
            ],
            default => throw new RuntimeException("{$kind} data can’t be copied."),
        });
    }

    /**
     * The snapshot's services by their preview key.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, Service>
     */
    private static function services(array $snapshot): array
    {
        $services = [];
        foreach ((array) ($snapshot['projects'] ?? []) as $project) {
            foreach ((array) ($project['environments'] ?? []) as $environment) {
                foreach ((array) ($environment['services'] ?? []) as $service) {
                    $services["{$service['kind']}:{$service['id']}"] = $service;
                }
            }
        }

        return $services;
    }
}
