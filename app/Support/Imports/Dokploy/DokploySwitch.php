<?php

namespace App\Support\Imports\Dokploy;

use App\Mcp\Tools\Service\ServiceView;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Projects\Placement;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Switches a moved app's domains from Dokploy's copy to ServerOS's, through
 * Dokploy's own Traefik, which keeps ports 80 and 443 and the certificates
 * for now: the apps join Dokploy's network, then a route file of ServerOS's
 * own, written in Traefik's folder from inside its container (adopted first,
 * which changes nothing about it), sends each domain to them ahead of
 * Dokploy's routes. Each domain is then checked through Traefik; if any
 * doesn't answer from ServerOS, the file goes and Dokploy serves them all
 * again. Switching back is removing the file.
 *
 * @phpstan-import-type Service from DokploySnapshot
 */
final class DokploySwitch
{
    /** Dokploy's network, which its Traefik reaches services on. */
    public const NETWORK = 'dokploy-network';

    /** Traefik's folder of routes, inside its container and on the machine. */
    private const ROUTES_DIR = '/etc/dokploy/traefik/dynamic';

    /** The longest a switch's job may run: Traefik answers in a second, so this is a lot of domains. */
    private const TIMEOUT = 3600;

    /** Partway through switching, or switching back. */
    public const BUSY = ['preparing', 'adopting', 'switching', 'reverting'];

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * Starts switching: apps not on Dokploy's network yet join it first, and
     * once they all have, the routes go in.
     *
     * @return list<string> the domains it will switch
     */
    public function start(Import $import, User $user): array
    {
        $machine = $this->machine($import);
        if (in_array($import->handoff_state, [...DokployHandoff::BUSY, 'handed'], true) || $import->handed_at !== null) {
            throw new RuntimeException(__('ServerOS’s proxy has ports 80 and 443. Hand them back to Dokploy’s Traefik first.'));
        }
        $stale = $this->stale($import);
        if (in_array($import->switch_state, self::BUSY, true) && ! $stale) {
            throw new RuntimeException(__('It’s switching already. Wait for it to finish.'));
        }
        $targets = $this->targets($import, $machine);
        if ($targets === []) {
            throw new RuntimeException(__('No moved app has a domain to switch. Move them first, or check the notes on each.'));
        }
        $joining = array_values(array_filter($targets, fn (array $t) => ! $t['joined']));
        // Holding the import's row: a data copy can't start between the check and the claim, and
        // a deploy of an earlier try, finishing late, waits until its app is no longer marked with it.
        $claimed = DB::transaction(function () use ($import, $stale, $targets, $joining) {
            Import::query()->whereKey($import->id)->lockForUpdate()->first();
            if (DokployData::copying($import)) {
                throw new RuntimeException(__('A database’s data is still copying. Wait for it to finish, then switch.'));
            }
            if (! $this->claim($import, null, ['switched', 'failed', 'reverted'], 'preparing', $stale)) {
                return false;
            }
            // Every app is marked first, so one that joins straight away can't start the routes before the rest have.
            // Written as queries: the items were read before, and a save skips a value it thinks is there already.
            $import->items()->update(['route_state' => null, 'route_job_id' => null]);
            $import->items()->whereKey(array_map(fn (array $t) => $t['item']->id, $joining))->update(['route_state' => 'joining']);
            $import->items()->whereKey(array_map(fn (array $t) => $t['item']->id, array_filter($targets, fn (array $t) => $t['joined'])))->update(['route_state' => 'ready']);

            return true;
        });
        if (! $claimed) {
            throw new RuntimeException(__('It’s switching already. Wait for it to finish.'));
        }
        $jobs = [];
        foreach ($joining as $target) {
            $item = $target['item'];
            try {
                $job = $this->queue->deploy($machine, $user, $target['rejoin']);
            } catch (RuntimeException $e) {
                $import->items()->where('route_state', 'joining')->whereNull('route_job_id')->update(['route_state' => null]);
                $import->items()->whereKey($item->id)->update(['route_state' => 'failed']);
                $import->forceFill(['switch_state' => 'failed', 'switch_note' => __(':app couldn’t join Dokploy’s network: :why', ['app' => (string) $item->service, 'why' => $e->getMessage()])])->save();

                throw new RuntimeException((string) $import->switch_note, 0, $e);
            }
            $import->items()->whereKey($item->id)->update(['route_job_id' => $job->id]);
            $jobs[] = $job;
        }
        if ($jobs === []) {
            $this->route($import, $user);
        }
        foreach ($jobs as $job) {
            $this->settle($job);
        }
        if ($import->refresh()->switch_state === 'failed') {
            throw new RuntimeException((string) ($import->switch_note ?? __('Couldn’t switch the domains.')));
        }

        return array_values(array_unique(array_merge(...array_map(fn (array $t) => array_column($t['domains'], 'host'), $targets))));
    }

    /** Takes ServerOS's routes out of Traefik, so Dokploy serves every domain again. */
    public function back(Import $import, User $user): void
    {
        $machine = $this->machine($import);
        if (in_array($import->handoff_state, [...DokployHandoff::BUSY, 'handed'], true) || $import->handed_at !== null) {
            throw new RuntimeException(__('ServerOS’s proxy has ports 80 and 443. Hand them back to Dokploy’s Traefik first.'));
        }
        // One stuck partway can be switched back too: taking the routes out is always safe.
        $stale = $this->stale($import);
        if ((! in_array($import->switch_state, ['switched', 'failed'], true) && ! $stale) || ! $this->claim($import, false, ['switched', 'failed'], 'reverting', $stale)) {
            throw new RuntimeException(__('Its domains aren’t switched, so there’s nothing to switch back.'));
        }
        try {
            $this->exec($import, $user, $machine, 'reverting', self::revertCommand(), ['FILE' => self::file($import)], 60);
        } catch (RuntimeException $e) {
            // Nothing ran, so domains that were on ServerOS still are.
            $import->forceFill(['switch_state' => $import->switched_at !== null ? 'switched' : 'failed', 'switch_note' => $e->getMessage()])->save();

            throw $e;
        }
    }

    /**
     * Moves the import to $to in one statement, when it's in one of $from (or
     * has no switch yet, unless $none is false, or is stuck where it is, when
     * $stale). False when another request got there first.
     *
     * @param  list<string>  $from
     */
    private function claim(Import $import, ?bool $none, array $from, string $to, bool $stale = false): bool
    {
        $state = $import->switch_state;
        $job = $import->switch_job_id;
        $seen = $import->updated_at;
        $claimed = Import::query()->whereKey($import->id)
            // Never while ServerOS's proxy has, or is taking, the ports: a handoff starting at the same moment wins or loses as a whole.
            ->where(fn ($q) => $q->whereNull('handoff_state')->orWhereNotIn('handoff_state', [...DokployHandoff::BUSY, 'handed']))
            ->whereNull('handed_at')
            ->where(function ($q) use ($none, $from, $stale, $state, $job, $seen) {
                $q->whereIn('switch_state', $from);
                if ($none !== false) {
                    $q->orWhereNull('switch_state');
                }
                // Only as it was when found stale: a claim moves updated_at on, so a second request at once finds no row.
                if ($stale && $state !== null && $seen !== null) {
                    $q->orWhere(fn ($q) => $q->where('switch_state', $state)->where('updated_at', $seen)
                        ->where(fn ($q) => $job === null ? $q->whereNull('switch_job_id') : $q->where('switch_job_id', $job)));
                }
            })
            ->update([
                'switch_state' => $to, 'switch_job_id' => null, 'switch_note' => null, 'updated_at' => now(),
                // A switch, or a switch back, stuck partway may have left its routes in Traefik: it counts as switched until a switch back says they're gone.
                ...($stale && in_array($state, ['switching', 'reverting'], true) && $import->switched_at === null ? ['switched_at' => now()] : []),
            ]);
        $import->refresh();

        return $claimed === 1;
    }

    /** Whether a switch said to be underway is stuck, so it can be switched back or started again. */
    public function stuck(Import $import): bool
    {
        return $this->stale($import);
    }

    /**
     * Whether a switch said to be underway isn't: its jobs are over without
     * word reaching it, or gone. A job the panel stopped waiting for may
     * still run on the machine, so it counts only once its time is up.
     */
    private function stale(Import $import): bool
    {
        if (! in_array($import->switch_state, self::BUSY, true)) {
            return false;
        }
        $claimedLongAgo = $import->updated_at === null || $import->updated_at->lt(now()->subMinutes(5));
        if ($import->switch_state === 'preparing') {
            $ids = $import->items()->where('route_state', 'joining')->whereNotNull('route_job_id')->pluck('route_job_id')->all();
            $running = $ids !== [] && DaemonJob::query()->whereKey($ids)->get()->contains(fn (DaemonJob $job) => self::mayRun($job));

            return ! $running && $claimedLongAgo;
        }
        $job = $import->switch_job_id === null ? null : DaemonJob::query()->find($import->switch_job_id);
        if ($job === null) {
            // Claimed but not queued yet: give the request that claimed it time to finish.
            return $claimedLongAgo;
        }

        return ! self::mayRun($job);
    }

    /** Whether a job may still be running on the machine: active, or stopped by the panel and not yet past its time. */
    private static function mayRun(DaemonJob $job): bool
    {
        if ($job->isActive()) {
            return true;
        }
        $timeout = (int) ($job->command['timeout_secs'] ?? self::TIMEOUT);

        return $job->state === 'cancelled' && ! ($job->updated_at?->lt(now()->subSeconds($timeout + 60)) ?? true);
    }

    /** A switch's job finished: an app joining Dokploy's network, the adopt, or the switch itself. */
    public function jobFinished(DaemonJob $job): void
    {
        if ($job->kind === 'deploy') {
            $importId = ImportItem::query()->where('route_job_id', $job->id)->value('import_id');
            if ($importId === null) {
                return;
            }
            // Under the import's row lock, like a switch's claim: a deploy from an earlier try, finishing
            // as a new one starts, finds its app marked afresh and changes nothing.
            $import = DB::transaction(function () use ($job, $importId) {
                $import = Import::query()->whereKey($importId)->lockForUpdate()->first();
                $item = ImportItem::query()->where('route_job_id', $job->id)->where('route_state', 'joining')->first();
                if ($import === null || $item === null) {
                    return null;
                }
                $item->forceFill(['route_state' => $job->state === 'succeeded' ? 'ready' : 'failed'])->save();
                if ($import->switch_state !== 'preparing' || $import->items()->where('route_state', 'joining')->exists()) {
                    return null;
                }

                // The last two apps can join at once: only one of them goes on to the routes.
                return $this->claim($import, false, ['preparing'], 'adopting') ? $import : null;
            });
            if ($import === null) {
                return;
            }
            $failed = $import->items()->where('route_state', 'failed')->pluck('service')->all();
            $user = $job->user ?? $import->user;
            if ($failed !== [] || $user === null) {
                $import->forceFill(['switch_state' => 'failed', 'switch_note' => __('These apps couldn’t join Dokploy’s network, so nothing switched: :apps.', ['apps' => implode(', ', $failed)])])->save();

                return;
            }
            $this->route($import, $user);

            return;
        }

        if (! in_array($job->kind, ['adopt', 'service_exec'], true)) {
            return;
        }
        $import = Import::query()->where('switch_job_id', $job->id)->first();
        if ($import === null) {
            return;
        }
        $output = ServiceView::output($job);

        if ($job->kind === 'adopt' && $import->switch_state === 'adopting') {
            $user = $job->user ?? $import->user;
            if ($job->state !== 'succeeded' || $user === null) {
                $this->record($import, $job, 'adopting', ['switch_state' => 'failed', 'switch_note' => is_string($job->error['message'] ?? null) ? $job->error['message'] : __('ServerOS couldn’t take over Dokploy’s Traefik to switch the domains.')]);

                return;
            }
            // Taken off the adopt first: a switch back that took the switch over since keeps it.
            if (! $this->record($import, $job, 'adopting', ['switch_job_id' => null])) {
                return;
            }
            // The machine reports Traefik as ServerOS's at its next scan; the adopt says so now.
            $this->route($import, $user, adopted: true);

            return;
        }

        $ok = $job->state === 'succeeded' && (int) ($job->result['exit_code'] ?? -1) === 0;
        $note = implode("\n", array_slice($output, -20)) ?: (is_string($job->error['message'] ?? null) ? $job->error['message'] : null);
        if ($import->switch_state === 'switching') {
            if ($this->record($import, $job, 'switching', ['switch_state' => $ok ? 'switched' : 'failed', 'switch_note' => $note, ...($ok ? ['switched_at' => now()] : [])])) {
                Activity::system($import->workspace_id, $ok ? 'import.switched' : 'import.switch_failed', $import->label, $import->machine, ['note' => $ok ? end($output) : null]);
            }
        } elseif ($import->switch_state === 'reverting') {
            // A revert that didn't run leaves domains that were on ServerOS there.
            $this->record($import, $job, 'reverting', $ok
                ? ['switch_state' => 'reverted', 'switch_note' => $note, 'switched_at' => null]
                : ['switch_state' => $import->switched_at !== null ? 'switched' : 'failed', 'switch_note' => $note]);
        }
    }

    /**
     * Writes what a job said, only while the switch still waits on that job
     * in $from. One taken over since (a stale switch, switched back) keeps
     * its new state, however late the old job's word comes.
     *
     * @param  array<string, mixed>  $set
     */
    private function record(Import $import, DaemonJob $job, string $from, array $set): bool
    {
        $recorded = Import::query()->whereKey($import->id)->where('switch_job_id', $job->id)->where('switch_state', $from)
            ->update([...$set, 'updated_at' => now()]);
        $import->refresh();

        return $recorded === 1;
    }

    /**
     * Every moved app with a domain to switch, and what joins it to Dokploy's
     * network when it isn't on it yet. Apps with basic auth in Dokploy stay
     * on Dokploy: switching them would serve them without it.
     *
     * @return list<array{item: ImportItem, domains: list<array{host: string, path: string, port: int, https: bool}>, alias: string, joined: bool, rejoin: array<string, mixed>}>
     */
    public function targets(Import $import, Machine $machine): array
    {
        $services = self::services($import->snapshot ?? []);
        $targets = [];
        foreach ($import->items()->where('state', ImportItem::DONE)->whereNotNull('service')->orderBy('id')->get() as $item) {
            $service = $services[$item->key] ?? null;
            if ($service === null || ! in_array($service['kind'], ['application', 'compose'], true) || $service['domains'] === [] || $service['security'] > 0) {
                continue;
            }
            $deploy = Placement::latestDeploy($machine, (string) $item->service);
            $spec = is_array($deploy?->command['job'] ?? null) ? $deploy->command['job'] : null;
            if ($spec === null) {
                continue;
            }
            $target = $service['kind'] === 'compose'
                ? $this->composeTarget($item, $service, $spec)
                : $this->appTarget($item, $service, $spec);
            if ($target !== null) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param  Service  $service
     * @param  array<string, mixed>  $spec
     * @return array{item: ImportItem, domains: list<array{host: string, path: string, port: int, https: bool}>, alias: string, joined: bool, rejoin: array<string, mixed>}|null
     */
    private function appTarget(ImportItem $item, array $service, array $spec): ?array
    {
        $port = is_int($spec['port'] ?? null) ? $spec['port'] : null;
        $domains = [];
        foreach ($service['domains'] as $domain) {
            $at = $domain['port'] ?? $port;
            if (is_int($at) && ($host = self::host($domain)) !== null) {
                $domains[] = ['host' => $host, 'path' => $domain['path'], 'port' => $at, 'https' => $domain['https']];
            }
        }
        if ($domains === []) {
            return null;
        }

        return [
            'item' => $item,
            'domains' => $domains,
            // The daemon names an app on its network after the app.
            'alias' => (string) $item->service,
            'joined' => ($spec['network'] ?? null) === self::NETWORK,
            'rejoin' => [...$spec, 'network' => self::NETWORK],
        ];
    }

    /**
     * A Compose app's services with domains join Dokploy's network too, as
     * `serveros-<app>-<service>`, next to their own.
     *
     * @param  Service  $service
     * @param  array<string, mixed>  $spec
     * @return array{item: ImportItem, domains: list<array{host: string, path: string, port: int, https: bool}>, alias: string, joined: bool, rejoin: array<string, mixed>}|null
     */
    private function composeTarget(ImportItem $item, array $service, array $spec): ?array
    {
        $file = $spec['files']['compose.yaml'] ?? null;
        $web = null;
        foreach ($service['domains'] as $domain) {
            if (is_string($domain['service']) && is_int($domain['port']) && self::host($domain) !== null) {
                $web = $domain['service'];
                break;
            }
        }
        if (! is_string($file) || $web === null) {
            return null;
        }
        try {
            $compose = Yaml::parse($file);
        } catch (ParseException) {
            return null;
        }
        if (! is_array($compose) || ! is_array($compose['services'][$web] ?? null)) {
            return null;
        }
        $alias = "serveros-{$item->service}-{$web}";
        $domains = [];
        foreach ($service['domains'] as $domain) {
            if ($domain['service'] === $web && is_int($domain['port']) && ($host = self::host($domain)) !== null) {
                $domains[] = ['host' => $host, 'path' => $domain['path'], 'port' => $domain['port'], 'https' => $domain['https']];
            }
        }
        if ($domains === []) {
            return null;
        }
        $networks = $compose['services'][$web]['networks'] ?? null;
        $own = is_array($networks) ? (array_is_list($networks) ? array_fill_keys($networks, null) : $networks) : ['default' => null];
        // Joined means the alias the routes use, on Dokploy's network as it is, not one of the stack's own.
        $joined = in_array($alias, (array) ($own[self::NETWORK]['aliases'] ?? []), true)
            && ($compose['networks'][self::NETWORK]['external'] ?? false) === true;
        if (! $joined) {
            $aliases = array_values(array_unique([...(array) ($own[self::NETWORK]['aliases'] ?? []), $alias]));
            $compose['services'][$web]['networks'] = [...$own, self::NETWORK => [...(is_array($own[self::NETWORK] ?? null) ? $own[self::NETWORK] : []), 'aliases' => $aliases]];
            $compose['networks'] = [...(is_array($compose['networks'] ?? null) ? $compose['networks'] : []), self::NETWORK => ['external' => true]];
        }
        $rejoined = Yaml::dump($compose, 8, 2, Yaml::DUMP_NULL_AS_TILDE);

        return [
            'item' => $item,
            'domains' => $domains,
            'alias' => $alias,
            'joined' => $joined,
            'rejoin' => [...$spec, 'files' => ['compose.yaml' => $rejoined], 'commit' => sha1("dokploy-compose\n".$rejoined)],
        ];
    }

    /** Writes the routes once every app is on Dokploy's network, adopting Traefik first when it has to. */
    private function route(Import $import, User $user, bool $adopted = false): void
    {
        $machine = $this->machine($import);
        $traefik = self::traefik($machine);
        if ($traefik === null) {
            $import->forceFill(['switch_state' => 'failed', 'switch_note' => __('Dokploy’s Traefik isn’t running on :machine, so there’s nothing to switch through.', ['machine' => $machine->name])])->save();

            return;
        }
        if (! $adopted && ($traefik['details']['managed'] ?? null) !== 'true') {
            try {
                $job = $this->queue->queue($machine, $user, 'adopt', ['type' => 'adopt', 'service' => (string) $traefik['key'], 'dry_run' => false], (string) $traefik['key']);
            } catch (RuntimeException $e) {
                $import->forceFill(['switch_state' => 'failed', 'switch_note' => $e->getMessage()])->save();

                return;
            }
            $import->forceFill(['switch_state' => 'adopting', 'switch_job_id' => $job->id])->save();
            $this->settle($job);

            return;
        }

        $targets = $this->targets($import, $machine);
        $checks = array_sum(array_map(fn (array $t) => count($t['domains']), $targets));
        // Each domain gets up to 15 seconds to answer, and the job outlives them all.
        try {
            $this->exec($import, $user, $machine, 'switching', self::switchCommand(), [
                'FILE' => self::file($import),
                'ROUTES' => self::routes($import, $targets),
                'CHECKS' => implode(' ', array_merge(...array_map(fn (array $t) => array_map(
                    fn (array $d) => implode(',', [$d['host'], $d['https'] ? 'https' : 'http', $d['path']]),
                    $t['domains'],
                ), $targets))),
            ], 60 + $checks * 20);
        } catch (RuntimeException $e) {
            // Nothing was written, so Dokploy still serves every domain; Switch domains can run again.
            $import->forceFill(['switch_state' => 'failed', 'switch_note' => $e->getMessage()])->save();
        }
    }

    /**
     * Runs a script in Dokploy's Traefik container.
     *
     * @param  array<string, string>  $env
     */
    private function exec(Import $import, User $user, Machine $machine, string $state, string $command, array $env, int $timeout): void
    {
        $traefik = self::traefik($machine);
        if ($traefik === null) {
            throw new RuntimeException(__('Dokploy’s Traefik isn’t running on :machine. Start it in Dokploy, and it serves every domain without ServerOS’s routes.', ['machine' => $machine->name]));
        }
        $job = $this->queue->queue($machine, $user, 'service_exec', [
            'type' => 'service_exec',
            'service' => (string) $traefik['key'],
            'command' => $command,
            'timeout_secs' => min($timeout, self::TIMEOUT),
            'env' => (object) $env,
        ], (string) $traefik['key'], min($timeout, self::TIMEOUT) + 60);
        $import->forceFill(['switch_state' => $state, 'switch_job_id' => $job->id])->save();
        $this->settle($job);
    }

    /** A job the machine finished before the import was linked to it. */
    private function settle(DaemonJob $job): void
    {
        $job->refresh();
        if (! $job->isActive()) {
            $this->jobFinished($job);
        }
    }

    /**
     * ServerOS's routes, as a Traefik file: each domain to its app on
     * Dokploy's network, ahead of Dokploy's own routes, marked as served by
     * ServerOS so the check can tell.
     *
     * @param  list<array{item: ImportItem, domains: list<array{host: string, path: string, port: int, https: bool}>, alias: string, joined: bool, rejoin: array<string, mixed>}>  $targets
     */
    public static function routes(Import $import, array $targets): string
    {
        $routers = [];
        $services = [];
        $n = 0;
        foreach ($targets as $target) {
            foreach ($target['domains'] as $domain) {
                $n++;
                $name = "serveros-import-{$import->id}-{$n}";
                $rule = 'Host(`'.$domain['host'].'`)'.($domain['path'] !== '/' ? ' && PathPrefix(`'.$domain['path'].'`)' : '');
                $services[$name] = ['loadBalancer' => ['servers' => [['url' => "http://{$target['alias']}:{$domain['port']}"]], 'passHostHeader' => true]];
                if ($domain['https']) {
                    $routers["{$name}-web"] = ['rule' => $rule, 'entryPoints' => ['web'], 'middlewares' => ['serveros-served', 'redirect-to-https@file'], 'service' => $name, 'priority' => 100000];
                    $routers["{$name}-websecure"] = ['rule' => $rule, 'entryPoints' => ['websecure'], 'middlewares' => ['serveros-served'], 'service' => $name, 'priority' => 100000, 'tls' => ['certResolver' => 'letsencrypt']];
                } else {
                    $routers["{$name}-web"] = ['rule' => $rule, 'entryPoints' => ['web'], 'middlewares' => ['serveros-served'], 'service' => $name, 'priority' => 100000];
                }
            }
        }

        return Yaml::dump(['http' => [
            'middlewares' => ['serveros-served' => ['headers' => ['customResponseHeaders' => ['X-Served-By' => 'serveros']]]],
            'routers' => $routers,
            'services' => $services,
        ]], 8, 2);
    }

    /**
     * Writes the routes, then asks Traefik for each domain until ServerOS
     * answers it; when one doesn't, the file goes again and Dokploy serves
     * them all as before.
     */
    public static function switchCommand(): string
    {
        return implode("\n", [
            'set -e',
            'umask 022',
            // Unless every domain answered, the routes go again however it ends: an error, a check that failed, or being stopped.
            'kept=0',
            'trap \'[ "$kept" = 1 ] || rm -f "$FILE" "$FILE.tmp"\' EXIT',
            'trap \'exit 5\' TERM INT HUP',
            'printf \'%s\n\' "$ROUTES" > "$FILE.tmp"',
            'mv "$FILE.tmp" "$FILE"',
            'failed=0; done=0',
            'for c in $CHECKS; do',
            '  h=${c%%,*}; rest=${c#*,}; s=${rest%%,*}; p=${rest#*,}',
            // Each domain gets 15 seconds, and each try 5 of them: an app that takes the connection and never answers can't hold the rest up.
            '  ok=0; end=$(($(date +%s) + 15))',
            '  while :; do',
            // Traefik marks its own 502 when the app doesn't answer, so the status counts too.
            '    out=$(wget -q -S -T 5 -O /dev/null --no-check-certificate --header "Host: $h" "$s://127.0.0.1$p" 2>&1 || true)',
            '    if printf \'%s\\n\' "$out" | grep -qi "x-served-by: serveros" && ! printf \'%s\\n\' "$out" | grep -qE "HTTP/[0-9.]+ 50[234]"; then ok=1; break; fi',
            '    [ "$(date +%s)" -lt "$end" ] || break',
            '    sleep 1',
            '  done',
            '  if [ $ok = 1 ]; then echo "$h answers from ServerOS."; done=$((done + 1)); else echo "$h didn’t answer from ServerOS."; failed=1; fi',
            'done',
            'if [ $failed = 1 ]; then rm -f "$FILE"; echo "Switched back: Dokploy serves every domain again."; exit 4; fi',
            'kept=1',
            'if [ $done = 1 ]; then echo "Switched 1 domain to ServerOS."; else echo "Switched $done domains to ServerOS."; fi',
        ]);
    }

    public static function revertCommand(): string
    {
        return implode("\n", ['set -e', 'rm -f "$FILE"', 'echo "Dokploy serves every domain again."']);
    }

    /**
     * A domain's host, when it and its path go into Traefik's rule and the
     * check as they are: plain names and paths only, so none can reach
     * past them. Others (wildcards, say) stay on Dokploy.
     *
     * @param  array{host: string, path: string}  $domain
     */
    public static function host(array $domain): ?string
    {
        $host = strtolower($domain['host']);

        return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $host) === 1 && preg_match('#^/[A-Za-z0-9._~/%-]*\z#', $domain['path']) === 1 ? $host : null;
    }

    /**
     * Whether its domains are, or may be, on ServerOS: switching, switched,
     * or a switch back that didn't finish. ServerOS's databases take the
     * writes then, and its routes are still in Traefik.
     */
    public static function live(Import $import): bool
    {
        return in_array($import->switch_state, [...self::BUSY, 'switched'], true) || $import->switched_at !== null
            || in_array($import->handoff_state, [...DokployHandoff::BUSY, 'handed'], true) || $import->handed_at !== null;
    }

    private static function file(Import $import): string
    {
        return self::ROUTES_DIR."/serveros-import-{$import->id}.yml";
    }

    private function machine(Import $import): Machine
    {
        $machine = $import->machine;
        if ($machine === null) {
            throw new RuntimeException(__('Choose the machine to move it to first.'));
        }
        if (! DaemonJobQueue::canExecEnv($machine) || ! DaemonJobQueue::canDeployBuild($machine)) {
            throw new RuntimeException(__(':machine’s daemon is too old to switch domains. It updates itself, or run “sudo serverosd update” on the machine.', ['machine' => $machine->name]));
        }

        return $machine;
    }

    /**
     * Dokploy's Traefik, as the machine reported it.
     *
     * @return array<string, mixed>|null
     */
    public static function traefik(Machine $machine): ?array
    {
        foreach ((array) ($machine->inventory['services'] ?? []) as $found) {
            if (is_array($found) && str_starts_with((string) ($found['key'] ?? ''), 'docker:')
                && ltrim((string) ($found['name'] ?? ''), '/') === 'dokploy-traefik' && ($found['status'] ?? 'running') === 'running') {
                return $found;
            }
        }

        return null;
    }

    /**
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
