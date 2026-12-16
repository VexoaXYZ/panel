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
use App\Support\Deploys\AppReleases;
use App\Support\Projects\Placement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Switches a moved app's domains from Dokploy's copy to ServerOS's, through
 * Dokploy's own Traefik, which keeps ports 80 and 443 and the certificates
 * for now: the apps join Dokploy's network, then ServerOS reads Traefik's
 * routes and asks each copy straight from Traefik's container, and only
 * then writes a route file of its own in Traefik's folder (adopted first,
 * which changes nothing about it), ahead of Dokploy's routes. Each domain
 * is then asked through Traefik and must answer as its copy does; if one
 * doesn't, the routes from before go back. Switching back is removing the
 * file (adopting Traefik again first when ServerOS doesn't manage it), then
 * putting each app back on the network it had. Apps Traefik
 * does more for than send them requests (basic auth, redirects,
 * middlewares, paths it rewrites), or whose env still names one of
 * Dokploy's services, stay on Dokploy, and say why.
 *
 * @phpstan-import-type Service from DokploySnapshot
 * @phpstan-import-type Domain from DokploySnapshot
 *
 * @phpstan-type Route array{host: string, path: string, port: int, https: bool, alias: string, tls: array<string, string>|null}
 * @phpstan-type From array{network?: string|null, services?: array<string, list<mixed>>, top?: list<mixed>}
 * @phpstan-type Reach array{labels: list<string>, alias: string}
 * @phpstan-type Target array{item: ImportItem, domains: list<Route>, joined: bool, rejoin: array<string, mixed>, own: string, from: From, reach: list<Reach>}
 */
final class DokploySwitch
{
    /** Dokploy's network, which its Traefik reaches services on. */
    public const NETWORK = 'dokploy-network';

    /** Dokploy's own services on its network, besides the ones it runs for people. */
    private const DOKPLOY_OWN = ['dokploy-postgres', 'dokploy-redis'];

    /** Traefik's folder of routes, inside its container and on the machine. */
    private const ROUTES_DIR = '/etc/dokploy/traefik/dynamic';

    /** The longest a switch's job may run: Traefik answers in a second, so this is a lot of domains. */
    private const TIMEOUT = 3600;

    /**
     * ServerOS's routes come before Dokploy's, whose priority is its rule's
     * length (Traefik's default), and after Traefik's own (ACME's challenge
     * is the highest there is). A longer path adds to it, so a route for
     * /api comes before one for / on the same host.
     */
    public const PRIORITY = 1000000;

    /** Partway through switching, or switching back. */
    public const BUSY = ['preparing', 'adopting', 'checking', 'switching', 'settling', 'reverting'];

    /** Partway through writing or checking the routes, which may be in Traefik then. */
    private const WRITING = ['switching', 'settling'];

    /**
     * What a switch back's jobs are marked with (daemon_jobs.trigger), and
     * one the person said to make even where Dokploy's apps don't answer.
     * A switch back carries on from each job's word, so the mark is how it
     * still knows which it is.
     */
    public const BACK = 'switch-back';

    public const BACK_ANYWAY = 'switch-back-any';

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * Whether Switch domains is on here at all (imports.dokploy.switch): off,
     * no switch starts, and its button isn't there. Switch back stays, for
     * an import switched before, so turning it off never takes the way back
     * away (anyToSwitchBack()).
     */
    public static function on(): bool
    {
        return (bool) config('imports.dokploy.switch');
    }

    /** Whether any import here has a switch that Switch back could take back, or finish: its tool is there for it, turned off too. */
    public static function anyToSwitchBack(): bool
    {
        return Import::query()->whereNotNull('switch_state')
            ->where(fn ($q) => $q->where('switch_state', '!=', 'reverted')
                ->orWhereHas('items', fn ($q) => $q->whereNotNull('route_from')))
            ->exists();
    }

    /**
     * Starts switching: apps not on Dokploy's network yet join it first, and
     * once they all have, Traefik's routes and the copies are checked, and
     * the routes go in.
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
        // What it read says which apps to join and route: a read underway would swap it partway through.
        if ($import->status !== Import::READY) {
            throw new RuntimeException(__('Wait until it’s read, then switch.'));
        }
        // A deploy taking an app off Dokploy's network would race the one joining it again.
        if ($this->leaving($import)) {
            throw new RuntimeException(__('Apps are still leaving Dokploy’s network. Wait for them, then switch.'));
        }
        $plan = $this->plan($import, $machine);
        if ($plan['copy'] !== []) {
            throw new RuntimeException($this->copyFirst($import, $plan['copy']));
        }
        $targets = $plan['targets'];
        if (($drops = $this->dropsLive($import, $targets, $plan['held'])) !== null) {
            throw new RuntimeException($drops);
        }
        if ($targets === []) {
            throw new RuntimeException(__('No moved app has a domain to switch. Move them first, or check the notes on each.'));
        }
        $joining = array_values(array_filter($targets, fn (array $t) => ! $t['joined']));
        // Holding the import's row: a data copy, or a read, can't start between the check and the claim, and
        // a deploy of an earlier try, finishing late, waits until its app is no longer marked with it.
        $claimed = DB::transaction(function () use ($import, $machine, $stale, $targets, $joining) {
            $locked = Import::query()->whereKey($import->id)->lockForUpdate()->first();
            // Read again since the plan above (Imports::readAgain() takes this lock too): it was made from what it read before.
            if ($locked === null || $locked->status !== Import::READY || $locked->getRawOriginal('read_at') !== $import->getRawOriginal('read_at')) {
                throw new RuntimeException(__('Wait until it’s read, then switch.'));
            }
            // Moved since the check above (MoveMachines takes this lock too, and won't move a machine an import switches on).
            if (! self::owns($import, $machine)) {
                throw new RuntimeException(self::movedAway($machine));
            }
            if (DokployData::copying($import)) {
                throw new RuntimeException(__('A database’s data is still copying. Wait for it to finish, then switch.'));
            }
            if (! $this->claim($import, null, ['switched', 'failed', 'reverted'], 'preparing', $stale)) {
                return false;
            }
            // Every app is marked first, so one that joins straight away can't start the routes before the rest have.
            // Written as queries: the items were read before, and a save skips a value it thinks is there already.
            // What's routed now stays so: those routes are in Traefik until this switch, or a switch back, replaces them.
            $import->items()->update(['route_state' => null, 'route_job_id' => null, 'route_note' => null]);
            $import->items()->whereKey(array_map(fn (array $t) => $t['item']->id, $joining))->update(['route_state' => 'joining']);
            // What each had before it joins, for Switch back to put back. Kept from the first switch that joined it.
            foreach ($joining as $target) {
                $import->items()->whereKey($target['item']->id)->whereNull('route_from')->update(['route_from' => json_encode($target['from'])]);
            }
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
                $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => __(':app couldn’t join Dokploy’s network: :why', ['app' => (string) $item->service, 'why' => $e->getMessage()])]);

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

    /**
     * Takes ServerOS's routes out of Traefik, so Dokploy serves every domain
     * again, then puts each app a switch joined to Dokploy's network back on
     * the one it had (leave()). Only once Dokploy's app for each switched
     * domain answers (revertCommand()), unless $anyway: the person chose to
     * switch back even so, and those domains stop working until the apps
     * run in Dokploy again.
     */
    public function back(Import $import, User $user, bool $anyway = false): void
    {
        $machine = $this->machine($import);
        if (in_array($import->handoff_state, [...DokployHandoff::BUSY, 'handed'], true) || $import->handed_at !== null) {
            throw new RuntimeException(__('ServerOS’s proxy has ports 80 and 443. Hand them back to Dokploy’s Traefik first.'));
        }
        // One stuck partway can be switched back too: taking the routes out is always safe.
        $stale = $this->stale($import);
        // And one switched back already, whose apps didn't all leave Dokploy's network.
        $from = ['switched', 'failed', ...($this->joinedStill($import) ? ['reverted'] : [])];
        $was = $import->switch_state;
        if ((! in_array($was, $from, true) && ! $stale) || ! $this->claim($import, false, $from, 'reverting', $stale)) {
            throw new RuntimeException(__('Its domains aren’t switched, so there’s nothing to switch back.'));
        }
        try {
            $this->revert($import, $user, $machine, anyway: $anyway);
        } catch (RuntimeException $e) {
            // Nothing ran, so domains that were on ServerOS still are, and ones switched back already stay so.
            $import->forceFill(['switch_state' => $this->kept($import) ? 'switched' : ($was === 'reverted' ? 'reverted' : 'failed'), 'switch_note' => $e->getMessage()])->save();

            throw $e;
        }
    }

    /**
     * Takes ServerOS's routes out from inside Traefik's container, adopting
     * it first when ServerOS doesn't manage it, as a switch does: Dokploy
     * may have started a new container since the switch (an update, a
     * restart of its stack), or ServerOS let the old one go. While domains
     * are, or may be, switched, the machine scans again first, unless it
     * just did ($looked): a scan from before may name a container that's
     * gone, or none, when it was taken while Dokploy swapped them, and the
     * machine doesn't always scan again by itself. The scan's or the adopt's
     * word carries the switch back on (jobFinished()), each job marked with
     * whether it's one to make $anyway.
     */
    private function revert(Import $import, User $user, Machine $machine, bool $adopted = false, bool $looked = false, bool $anyway = false): void
    {
        $trigger = $anyway ? self::BACK_ANYWAY : self::BACK;
        $traefik = self::traefik($machine);
        // Only while routes are, or may be, in Traefik: with none there, nothing waits on it.
        if (! $adopted && ! $looked && $this->kept($import)) {
            if (! self::owns($import, $machine)) {
                throw new RuntimeException(self::movedAway($machine));
            }
            // A scan of its own, not one already on its way, which may have looked before the click.
            $job = $this->queue->queue($machine, $user, 'discover', ['type' => 'discover'], null, 120, trigger: $trigger);
            $import->forceFill(['switch_state' => 'reverting', 'switch_job_id' => $job->id, 'switch_note' => __('Looking for Dokploy’s Traefik on :machine first.', ['machine' => $machine->name])])->save();
            $this->settle($job);

            return;
        }
        if (! $adopted && $traefik !== null && ($traefik['details']['managed'] ?? null) !== 'true') {
            if (! self::owns($import, $machine)) {
                throw new RuntimeException(self::movedAway($machine));
            }
            $job = $this->queue->queue($machine, $user, 'adopt', ['type' => 'adopt', 'service' => (string) $traefik['key'], 'dry_run' => false], (string) $traefik['key'], trigger: $trigger);
            // Still switching back: only the job it waits on is the adopt.
            $import->forceFill(['switch_state' => 'reverting', 'switch_job_id' => $job->id])->save();
            $this->settle($job);

            return;
        }
        $back = self::backProbes($import);
        $checks = $back === '' ? 0 : substr_count($back, "\n") + 1;
        // Each of Dokploy's apps gets up to 15 seconds to answer, once a switch still running has let go of the lock.
        $this->exec($import, $user, $machine, 'reverting', self::revertCommand(), [
            ...self::files($import),
            'BACK' => $back,
            'ANYWAY' => $anyway ? '1' : '',
            'LIMIT' => (string) (30 + $checks * 25),
        ], 120 + $checks * 25, $trigger);
    }

    /**
     * One line for each domain in ServerOS's routes, for revertCommand():
     * its host, path and scheme, and where Dokploy's own route sends it,
     * which Traefik goes back to once ServerOS's routes are out: an app's
     * service by its appName, a Compose app's container by Dokploy's names
     * for them (<appName>-<service>-1, or <appName>_<service> in a stack),
     * on the domain's port. "- -" when ServerOS can't tell.
     */
    private static function backProbes(Import $import): string
    {
        $services = self::services($import->snapshot ?? []);
        $lines = [];
        foreach ($import->items()->where('routed', true)->orderBy('id')->get() as $item) {
            $service = $services[$item->key] ?? null;
            foreach ($service === null ? [] : self::enabled($service['domains']) as $domain) {
                $host = self::host($domain);
                if ($host === null) {
                    continue;
                }
                $address = match (true) {
                    $service['kind'] === 'application' => $service['appName'],
                    ! is_string($domain['service']) || preg_match('/^[A-Za-z0-9_.-]+$/', $domain['service']) !== 1 => null,
                    $service['composeType'] === 'stack' => "{$service['appName']}_{$domain['service']}",
                    default => "{$service['appName']}-{$domain['service']}-1",
                };
                $known = $address !== null && preg_match('/^[A-Za-z0-9_.-]+$/', $address) === 1 && is_int($domain['port']);
                $lines[] = implode(' ', [$host, $domain['path'], $domain['https'] ? 'https' : 'http', $known ? $address : '-', $known ? $domain['port'] : '-']);
            }
        }

        return implode("\n", array_values(array_unique($lines)));
    }

    /**
     * The domains Dokploy's apps didn't answer for, when the last switch
     * back didn't go ahead for that (revertCommand()): Switch back anyway
     * is offered for them.
     *
     * @return list<string>
     */
    public function silentOnBack(Import $import): array
    {
        if (! in_array($import->switch_state, ['switched', 'failed'], true) || $import->switch_job_id === null) {
            return [];
        }
        $job = DaemonJob::query()->find($import->switch_job_id);
        if ($job === null || $job->kind !== 'service_exec' || ($job->command['job']['command'] ?? null) !== self::revertCommand()) {
            return [];
        }

        return self::silent(ServiceView::output($job));
    }

    /**
     * The domains a switch back found Dokploy's apps silent for, from its
     * "@dead host path code" lines.
     *
     * @param  list<string>  $output
     * @return list<string>
     */
    private static function silent(array $output): array
    {
        $domains = [];
        foreach ($output as $line) {
            if (preg_match('/^@dead (\S+) (\S+) (\d{3}|none)$/', $line, $m) === 1) {
                $domains[] = $m[1].($m[2] === '/' ? '' : $m[2]);
            }
        }

        return array_values(array_unique($domains));
    }

    /** Carries a switch back on from a job it waited on (revert()); one that can't go on leaves the domains where they are. */
    private function carryBack(Import $import, ?User $user, bool $adopted = false, bool $looked = false, bool $anyway = false): void
    {
        $machine = $import->machine;
        try {
            if ($machine === null || $user === null) {
                throw new RuntimeException(__('ServerOS couldn’t switch the domains back. Try again.'));
            }
            $this->revert($import, $user, $machine, $adopted, $looked, $anyway);
        } catch (RuntimeException $e) {
            // Nothing ran, so domains that were on ServerOS still are.
            $import->forceFill(['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $e->getMessage()])->save();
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
        // A switch, or a switch back, stuck partway may have left its routes in Traefik: it counts as switched until a switch back says they're gone.
        $mayBeLive = $stale && in_array($state, [...self::WRITING, 'reverting'], true);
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
                ...($mayBeLive && $import->switched_at === null ? ['switched_at' => now()] : []),
            ]);
        if ($claimed === 1 && $mayBeLive && in_array($state, self::WRITING, true)) {
            // So are the apps it was writing routes for.
            $import->items()->where('route_state', 'sent')->update(['routed' => true]);
        }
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
        $timeout = (int) ($job->command['timeout_secs'] ?? self::TIMEOUT);
        if ($job->isActive()) {
            // One the machine never answered, quiet for longer than its whole time, isn't running either.
            return ! ($job->updated_at?->lt(now()->subSeconds($timeout + 120)) ?? false);
        }

        return $job->state === 'cancelled' && ! ($job->updated_at?->lt(now()->subSeconds($timeout + 60)) ?? true);
    }

    /** A switch's job finished: an app joining Dokploy's network, the adopt, a check, the switch itself or a switch back. */
    public function jobFinished(DaemonJob $job): void
    {
        if ($job->kind === 'deploy') {
            $this->joined($job);

            return;
        }
        if ($job->kind === 'unadopt') {
            $this->unadopted($job);

            return;
        }
        if (! in_array($job->kind, ['adopt', 'service_exec', 'discover'], true)) {
            return;
        }
        $import = Import::query()->where('switch_job_id', $job->id)->first();
        if ($import === null) {
            return;
        }
        $output = ServiceView::output($job);
        $user = $job->user ?? $import->user;

        // A switch back's fresh look for Traefik (revert()): it carries on from what the machine has now.
        if ($job->kind === 'discover') {
            if ($import->switch_state === 'reverting' && $this->record($import, $job, 'reverting', ['switch_job_id' => null, 'switch_note' => null])) {
                $this->carryBack($import, $user, looked: true, anyway: $job->trigger === self::BACK_ANYWAY);
            }

            return;
        }

        // Adopted for a switch, or for a switch back (revert()).
        if ($job->kind === 'adopt' && in_array($import->switch_state, ['adopting', 'reverting'], true)) {
            $from = (string) $import->switch_state;
            if ($job->state !== 'succeeded' || $user === null) {
                $recorded = $this->record($import, $job, $from, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => is_string($job->error['message'] ?? null) ? $job->error['message']
                    : ($from === 'reverting' ? __('ServerOS couldn’t take over Dokploy’s Traefik to switch the domains back.') : __('ServerOS couldn’t take over Dokploy’s Traefik to switch the domains.'))]);
                if ($recorded && $from === 'adopting') {
                    $this->leave($import, $user ?? $import->user);
                }

                return;
            }
            // Taken off the adopt first: a switch back that took the switch over since keeps it.
            // ServerOS adopted Traefik for this, so lets it go again once nothing is switched.
            if (! $this->record($import, $job, $from, ['switch_job_id' => null, 'switch_adopted' => true])) {
                return;
            }
            if ($from === 'reverting') {
                // The machine reports Traefik as ServerOS's at its next scan; the adopt says so now.
                $this->carryBack($import, $user, adopted: true, anyway: $job->trigger === self::BACK_ANYWAY);

                return;
            }
            // The machine reports Traefik as ServerOS's at its next scan; the adopt says so now.
            $this->route($import, $user, adopted: true);

            return;
        }

        $ok = $job->state === 'succeeded' && (int) ($job->result['exit_code'] ?? -1) === 0;
        $note = self::note($output) ?? (is_string($job->error['message'] ?? null) ? $job->error['message'] : null);
        match ($import->switch_state) {
            'checking' => $this->checked($import, $job, $user, $ok, $output, $note),
            'switching', 'settling' => $this->written($import, $job, $user, $output, $note),
            'reverting' => $this->reverted($import, $job, $ok, $output, $note),
            default => null,
        };
    }

    /** An app joined Dokploy's network, or didn't: once all have, the check starts. Or one left it again (leave()). */
    private function joined(DaemonJob $job): void
    {
        $leaving = ImportItem::query()->where('route_job_id', $job->id)->where('route_state', 'leaving')->first();
        if ($leaving !== null) {
            $this->left($leaving, $job);

            return;
        }
        $importId = ImportItem::query()->where('route_job_id', $job->id)->value('import_id');
        if ($importId === null) {
            return;
        }
        // Under the import's row lock, like a switch's claim: a deploy from an earlier try, finishing
        // as a new one starts, finds its app marked afresh and changes nothing.
        $over = false;
        $import = DB::transaction(function () use ($job, $importId, &$over) {
            $import = Import::query()->whereKey($importId)->lockForUpdate()->first();
            $item = ImportItem::query()->where('route_job_id', $job->id)->where('route_state', 'joining')->first();
            if ($import === null || $item === null) {
                return null;
            }
            $item->forceFill(['route_state' => $job->state === 'succeeded' ? 'ready' : 'failed'])->save();
            // The switch ended without it (a deploy that couldn't be sent, a switch back): it leaves again.
            $over = ! in_array($import->switch_state, self::BUSY, true);
            if ($import->switch_state !== 'preparing' || $import->items()->where('route_state', 'joining')->exists()) {
                return null;
            }

            // The last two apps can join at once: only one of them goes on to the routes.
            return $this->claim($import, false, ['preparing'], 'adopting') ? $import : null;
        });
        if ($over && ($ended = Import::query()->whereKey($importId)->first()) !== null) {
            $this->leave($ended, $job->user ?? $ended->user);
        }
        if ($import === null) {
            return;
        }
        $failed = $import->items()->where('route_state', 'failed')->pluck('service')->all();
        $user = $job->user ?? $import->user;
        if ($failed !== [] || $user === null) {
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => __('These apps couldn’t join Dokploy’s network, so nothing switched: :apps.', ['apps' => implode(', ', $failed)])]);

            return;
        }
        $this->route($import, $user);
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
     * network when it isn't on it yet.
     *
     * @return list<Target>
     */
    public function targets(Import $import, Machine $machine): array
    {
        return $this->plan($import, $machine)['targets'];
    }

    /**
     * What Switch domains would do with each moved app that has a domain:
     * switch it, or leave it on Dokploy, and why. An app stays when Traefik
     * does more for it than send it requests (basic auth, redirects, paths
     * it strips or adds, middlewares, sign-in, its own entry point), when a
     * domain isn't a plain one, when its env still names one of Dokploy's
     * services (on Dokploy's network, which it joins, that name leads to
     * Dokploy's service), or when its host also serves a path from
     * something that stays: an app switches with all its domains or none, so
     * no domain of it is left writing to Dokploy's databases. An app also
     * waits while a moved database it may use has no copy of its data from
     * right before (uncopied()): copy lists those, and waiting those apps,
     * and nothing switches until they're copied.
     *
     * @return array{targets: list<Target>, held: array<string, string>, copy: list<string>, waiting: list<string>} held is by item key; copy is the databases to copy first, by their names on the machine; waiting is the apps that wait for them, by item key
     */
    public function plan(Import $import, Machine $machine): array
    {
        $snapshot = $import->snapshot ?? [];
        $services = self::services($snapshot);
        $names = self::dokployNames($services);
        [$items, $databases, $inUse] = self::moved($import);
        $candidates = [];
        $held = [];
        $copy = [];
        $waiting = [];
        foreach ($items as $item) {
            $service = $services[$item->key] ?? null;
            if ($service === null || ! in_array($service['kind'], ['application', 'compose'], true) || self::enabled($service['domains']) === []) {
                continue;
            }
            $deploy = Placement::latestDeploy($machine, (string) $item->service);
            $spec = is_array($deploy?->command['job'] ?? null) ? $deploy->command['job'] : null;
            if ($spec === null) {
                continue;
            }
            $reached = self::reaches($service, $spec, $names);
            $why = self::hold($service)
                ?? ($reached === null ? null : self::say('Stays on Dokploy when the domains switch: :key in its env names :name, which on Dokploy’s network leads to Dokploy’s own service.', ['key' => $reached[0], 'name' => $reached[1]]));
            $uncopied = $why === null ? self::uncopied(self::databasesOf($snapshot, $item->key, $databases), $inUse) : [];
            if ($uncopied !== []) {
                $why = self::say('Stays on Dokploy until the data of :names is copied again. Dokploy’s apps take writes until the switch, so a copy counts for :minutes minutes.', ['names' => implode(', ', $uncopied), 'minutes' => (string) self::copiedWithin()]);
                array_push($copy, ...$uncopied);
                $waiting[] = $item->key;
            }
            $target = $why ?? ($service['kind'] === 'compose'
                ? $this->composeTarget($import, $item, $service, $spec)
                : $this->appTarget($item, $service, $spec));
            if (is_string($target)) {
                $held[$item->key] = $target;
            } elseif ($target !== null) {
                $candidates[$item->key] = $target;
            }
        }
        do {
            $before = count($candidates);
            [$candidates, $held] = self::wholeHosts($services, $candidates, $held);
            [$candidates, $held] = self::together($snapshot, $databases, $candidates, $held);
        } while (count($candidates) !== $before);

        return ['targets' => array_values($candidates), 'held' => $held, 'copy' => array_values(array_unique($copy)), 'waiting' => $waiting];
    }

    /**
     * The moved databases among an import's moved items.
     *
     * @param  array<int, ImportItem>  $items
     * @return list<ImportItem>
     */
    private static function movedDatabases(array $items): array
    {
        return array_values(array_filter($items, fn (ImportItem $item) => $item->state === ImportItem::DONE && isset(DokployMove::DATABASES[explode(':', $item->key, 2)[0]])));
    }

    /**
     * Holds back, until nothing changes, every app that may use a moved
     * database (databasesOf()) that an app with a domain staying on Dokploy
     * may use too: switched, the two would write to different copies of it,
     * and a later switch would find ServerOS's copy in use and never copy
     * over what the other wrote to Dokploy's meanwhile. Apps that share a
     * database switch together or not at all. Redis isn't counted: it starts
     * empty, as a cache, and is never copied.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<ImportItem>  $databases  the moved ones
     * @param  array<string, Target>  $candidates
     * @param  array<string, string>  $held
     * @return array{0: array<string, Target>, 1: array<string, string>}
     */
    private static function together(array $snapshot, array $databases, array $candidates, array $held): array
    {
        $services = self::services($snapshot);
        // Each database's apps with a domain, whether they moved or not: one that didn't stays on Dokploy.
        $users = [];
        foreach ($services as $key => $service) {
            if (! in_array($service['kind'], ['application', 'compose'], true) || self::enabled($service['domains']) === []) {
                continue;
            }
            foreach (self::databasesOf($snapshot, $key, $databases) as $database) {
                if (! str_starts_with($database->key, 'redis:')) {
                    $users[$database->id] ??= ['name' => (string) $database->service, 'apps' => []];
                    $users[$database->id]['apps'][] = $key;
                }
            }
        }
        do {
            $changed = false;
            foreach ($users as $database) {
                $staying = array_values(array_filter($database['apps'], fn (string $key) => ! isset($candidates[$key])));
                if ($staying === []) {
                    continue;
                }
                foreach ($database['apps'] as $key) {
                    if (isset($candidates[$key])) {
                        $held[$key] = self::say('Stays on Dokploy when the domains switch: :app stays there and may use :database too, so the two would write to different copies of it. They switch together or not at all.', ['app' => $services[$staying[0]]['name'], 'database' => $database['name']]);
                        unset($candidates[$key]);
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        return [$candidates, $held];
    }

    /**
     * The moved services, the moved databases among them, and the databases
     * that apps whose domains are on ServerOS use: their copies there take
     * the writes now.
     *
     * @return array{0: Collection<int, ImportItem>, 1: list<ImportItem>, 2: array<int, true>}
     */
    private static function moved(Import $import): array
    {
        $snapshot = $import->snapshot ?? [];
        $items = $import->items()->where('state', ImportItem::DONE)->whereNotNull('service')->orderBy('id')->get();
        $databases = self::movedDatabases($items->all());
        $inUse = [];
        foreach ($items->where('routed', true) as $item) {
            foreach (self::databasesOf($snapshot, $item->key, $databases) as $database) {
                $inUse[$database->id] = true;
            }
        }

        return [$items, $databases, $inUse];
    }

    /**
     * Of the moved databases these apps may use, the ones to copy before
     * their domains leave Dokploy, by their names on the machine: the rule
     * plan() holds apps back by (uncopied()). The handoff asks it of every
     * app it gives domains, those behind basic auth too, which never switch.
     *
     * @param  list<ImportItem>  $apps
     * @return list<string>
     */
    public function uncopiedFor(Import $import, array $apps): array
    {
        $snapshot = $import->snapshot ?? [];
        [, $databases, $inUse] = self::moved($import);
        $copy = [];
        foreach ($apps as $app) {
            array_push($copy, ...self::uncopied(self::databasesOf($snapshot, $app->key, $databases), $inUse));
        }

        return array_values(array_unique($copy));
    }

    /**
     * The moved databases an app may use: those in its project in Dokploy,
     * and any other its env names (an app can use another project's), in
     * its own settings or the ones its project and environment share.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, ImportItem>  $databases  the moved ones
     * @return list<ImportItem>
     */
    private static function databasesOf(array $snapshot, string $key, array $databases): array
    {
        $found = [];
        foreach ((array) ($snapshot['projects'] ?? []) as $p => $project) {
            foreach ((array) ($project['environments'] ?? []) as $environment) {
                foreach ((array) ($environment['services'] ?? []) as $service) {
                    $found["{$service['kind']}:{$service['id']}"] = [
                        'project' => $p,
                        'appName' => (string) $service['appName'],
                        'env' => implode("\n", [(string) ($service['env'] ?? ''), (string) ($environment['env'] ?? ''), (string) ($project['env'] ?? '')]),
                    ];
                }
            }
        }
        $app = $found[$key] ?? null;
        if ($app === null) {
            return [];
        }

        return array_values(array_filter($databases, function (ImportItem $database) use ($found, $app) {
            $it = $found[$database->key] ?? null;

            return $it !== null && ($it['project'] === $app['project'] || preg_match(self::hostPattern($it['appName']), $app['env']) === 1);
        }));
    }

    /**
     * Of an app's databases, the ones whose data isn't copied from right
     * before, by their names on the machine. Dokploy's apps take writes
     * until the switch, and the copy is all ServerOS's database has: it
     * has to be copied, within the last imports.dokploy.switch_copied_within
     * minutes, or the app would serve from an empty, partial or old
     * database. Redis needs none (it starts empty: a cache), nor does a
     * database that apps whose domains are on ServerOS use ($inUse), whose
     * copy takes the writes already.
     *
     * @param  list<ImportItem>  $databases
     * @param  array<int, true>  $inUse  by item id
     * @return list<string>
     */
    private static function uncopied(array $databases, array $inUse): array
    {
        $since = now()->subMinutes(self::copiedWithin());
        $uncopied = [];
        foreach ($databases as $database) {
            if (str_starts_with($database->key, 'redis:') || isset($inUse[$database->id])) {
                continue;
            }
            if ($database->data_state !== 'copied' || $database->data_at === null || $database->data_at->lt($since)) {
                $uncopied[] = (string) $database->service;
            }
        }

        return $uncopied;
    }

    /**
     * Why nothing switches, or hands over, while databases' data needs
     * copying: copy it first. With domains on ServerOS, its databases take
     * the writes, so copying waits for a switch back.
     *
     * @param  list<string>  $names
     */
    public function copyFirst(Import $import, array $names, bool $handoff = false): string
    {
        $replace = ['names' => implode(', ', $names), 'minutes' => (string) self::copiedWithin()];

        return match (true) {
            $handoff && $this->kept($import) => self::say('Copy the data of :names first. Some domains are on ServerOS now, so switch them back, copy the data, then switch and hand the ports over again.', $replace),
            $handoff => self::say('Copy the data of :names first, then hand the ports over. Dokploy’s apps take writes until then, so a copy counts for :minutes minutes.', $replace),
            $this->kept($import) => self::say('Copy the data of :names first. Some domains are on ServerOS now, so switch them back, copy the data, then switch again.', $replace),
            default => self::say('Copy the data of :names first, then switch. Dokploy’s apps take writes until the switch, so a copy counts for :minutes minutes.', $replace),
        };
    }

    /**
     * Why a switch would send apps whose domains are on ServerOS now back to
     * Dokploy, or null. The new route file holds only what switches, so an
     * app held this time would go back to Dokploy's copy, and its databases,
     * which don't have what was written to ServerOS's since. That's refused
     * rather than asked: nothing it could ask makes those writes safe.
     *
     * @param  list<Target>  $targets
     * @param  array<string, string>  $held  by item key
     */
    private function dropsLive(Import $import, array $targets, array $held): ?string
    {
        $lines = [];
        foreach ($import->items()->where('routed', true)->whereKeyNot(array_map(fn (array $t) => $t['item']->id, $targets))->orderBy('id')->get() as $item) {
            $lines[] = ($item->service ?? $item->key).': '.($held[$item->key] ?? __('ServerOS finds no domain of it to switch now.'));
        }

        return $lines === [] ? null
            : __('Nothing switched. These apps have domains on ServerOS now, and switching again would send them back to Dokploy, whose databases don’t have what was written since. Switch back first, or fix what holds them:')."\n".implode("\n", $lines);
    }

    /** How recent a database's copy has to be for its apps to switch, in minutes. */
    public static function copiedWithin(): int
    {
        return max(1, (int) config('imports.dokploy.switch_copied_within', 30));
    }

    /**
     * Each moved app's row as Switch domains sees it: why it stays on
     * Dokploy, if it does, and whether its domains are on ServerOS now.
     *
     * @return array<string, array{held: string|null, live: bool}>
     */
    public function rows(Import $import): array
    {
        $machine = $import->machine;
        $held = $machine === null ? [] : $this->plan($import, $machine)['held'];
        $rows = [];
        foreach ($import->items()->whereNotNull('service')->get() as $item) {
            // What Traefik showed at the last switch, or else what the snapshot says.
            $why = $item->route_state === 'held' ? $item->route_note : ($held[$item->key] ?? null);
            if ($why !== null || $item->routed) {
                $rows[$item->key] = ['held' => $why, 'live' => $item->routed];
            }
        }

        return $rows;
    }

    /**
     * Why an app stays on Dokploy, from what Dokploy says of it: anything
     * Traefik does for it besides sending it requests, which ServerOS's
     * routes would leave out.
     *
     * @param  Service  $service
     */
    private static function hold(array $service): ?string
    {
        if ($service['security'] > 0) {
            return self::say('Stays on Dokploy when the domains switch: it has basic auth there.');
        }
        if ($service['redirects'] > 0) {
            return self::say('Stays on Dokploy when the domains switch: it has redirects there.');
        }
        foreach (self::enabled($service['domains']) as $domain) {
            $host = strtolower($domain['host']);
            $path = $domain['path'];
            $internal = $domain['internalPath'] ?? '/';
            if (self::host($domain) === null) {
                return self::say('Stays on Dokploy when the domains switch: :host isn’t a plain domain ServerOS can route.', ['host' => $host]);
            }
            if ((($domain['stripPath'] ?? false) && $path !== '/') || ($internal !== '/' && $internal !== $path)) {
                return self::say('Stays on Dokploy when the domains switch: :host strips or adds to the path there.', ['host' => $host]);
            }
            if ($domain['forwardAuth'] ?? false) {
                return self::say('Stays on Dokploy when the domains switch: :host signs people in first there.', ['host' => $host]);
            }
            $middlewares = $domain['middlewares'] ?? [];
            if ($middlewares !== []) {
                return self::say('Stays on Dokploy when the domains switch: Traefik runs middlewares for :host (:names).', ['host' => $host, 'names' => implode(', ', $middlewares)]);
            }
            if (($domain['entrypoint'] ?? null) !== null) {
                return self::say('Stays on Dokploy when the domains switch: :host comes in on its own entry point (:name).', ['host' => $host, 'name' => (string) $domain['entrypoint']]);
            }
        }

        return null;
    }

    /**
     * The names Dokploy's services answer to on its network, each with a
     * pattern that finds it as a host in an env value: every service's
     * appName (a Compose app's containers are <appName>-<service>-<n>), and
     * Dokploy's own database and Redis.
     *
     * @param  array<string, Service>  $services
     * @return array<string, string>
     */
    private static function dokployNames(array $services): array
    {
        $names = [];
        foreach (self::DOKPLOY_OWN as $name) {
            $names[$name] = self::hostPattern($name);
        }
        foreach ($services as $service) {
            $names[$service['appName']] = self::hostPattern($service['appName'], $service['kind'] === 'compose');
        }

        return $names;
    }

    /**
     * A pattern that finds a name where it's a host: on its own, after
     * "//" or "@", with a port or ".dokploy-network" after it. Not in a
     * path, a longer name or a domain, nor as a URL's scheme or user.
     */
    private static function hostPattern(string $name, bool $containers = false): string
    {
        return '/(?<![A-Za-z0-9_.-])(?<!(?<!\/)\/)'.preg_quote($name, '/').($containers ? '(?:-[A-Za-z0-9_-]+)?' : '')
            .'(?:\.'.preg_quote(self::NETWORK, '/').')?(?![A-Za-z0-9_-]|\.[A-Za-z0-9])(?!:\/\/)(?![^@\s\/?#]*@)/i';
    }

    /**
     * The first value in a moved app's env that names one of Dokploy's
     * services, as [its key, the name]: the move points the databases it
     * moved at ServerOS's copies, and on Dokploy's network any other name of
     * Dokploy's leads to Dokploy's service, live. A Compose app's env is its
     * settings, and the environment of each service that joins the network.
     *
     * @param  Service  $service
     * @param  array<string, mixed>  $spec
     * @param  array<string, string>  $names  as dokployNames() gives them
     * @return array{0: string, 1: string}|null
     */
    private static function reaches(array $service, array $spec, array $names): ?array
    {
        $env = [];
        foreach ((array) ($spec['env'] ?? []) as $key => $value) {
            if (is_scalar($value)) {
                $env[] = [(string) $key, (string) $value];
            }
        }
        if ($service['kind'] === 'compose') {
            $file = $spec['files']['compose.yaml'] ?? null;
            try {
                $compose = is_string($file) ? Yaml::parse($file) : null;
            } catch (ParseException) {
                $compose = null;
            }
            foreach (self::enabled($service['domains']) as $domain) {
                $environment = is_array($compose) && is_string($domain['service']) ? ($compose['services'][$domain['service']]['environment'] ?? null) : null;
                foreach (is_array($environment) ? $environment : [] as $key => $value) {
                    if (is_int($key) && is_string($value)) {
                        [$key, $value] = array_pad(explode('=', $value, 2), 2, '');
                    }
                    if (is_scalar($value)) {
                        $env[] = [(string) $key, (string) $value];
                    }
                }
            }
        }
        foreach ($env as [$key, $value]) {
            foreach ($names as $name => $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    return [$key, (string) $name];
                }
            }
        }

        return null;
    }

    /**
     * Domains Dokploy routes: a disabled one has no route in Traefik.
     *
     * @param  list<Domain>  $domains
     * @return list<Domain>
     */
    public static function enabled(array $domains): array
    {
        return array_values(array_filter($domains, fn (array $d) => $d['enabled'] ?? true));
    }

    /**
     * Holds back, until nothing changes, every app with a domain on a host
     * that also serves a path from something staying on Dokploy: a route of
     * ServerOS's for the host would take that path too, or leave the host
     * split between the two copies. Leaving the whole host on Dokploy is
     * always right; a route back to Dokploy's service for the path would
     * have to copy what Traefik does for it there.
     *
     * @param  array<string, Service>  $services
     * @param  array<string, Target>  $candidates
     * @param  array<string, string>  $held
     * @param  array<string, list<array{path: string, route: string}>>  $others  routes Traefik has for each host that aren't Dokploy's for a domain in the snapshot
     * @return array{0: array<string, Target>, 1: array<string, string>}
     */
    private static function wholeHosts(array $services, array $candidates, array $held, array $others = []): array
    {
        $paths = [];
        foreach ($services as $key => $service) {
            foreach (self::enabled($service['domains']) as $domain) {
                $paths[strtolower($domain['host'])][] = ['key' => $key, 'path' => $domain['path']];
            }
        }
        do {
            $changed = false;
            foreach ($candidates as $key => $target) {
                foreach ($target['domains'] as $route) {
                    $why = null;
                    foreach ($paths[$route['host']] ?? [] as $other) {
                        if (! isset($candidates[$other['key']])) {
                            $why = self::say('Stays on Dokploy when the domains switch: :host also serves :path from a service that stays there.', ['host' => $route['host'], 'path' => $other['path']]);
                            break;
                        }
                    }
                    foreach ($others[$route['host']] ?? [] as $other) {
                        $why ??= self::say('Stays on Dokploy when the domains switch: Traefik has another route for :host (:route).', ['host' => $route['host'], 'route' => $other['route']]);
                    }
                    if ($why !== null) {
                        $held[$key] = $why;
                        unset($candidates[$key]);
                        $changed = true;

                        continue 2;
                    }
                }
            }
        } while ($changed);

        return [$candidates, $held];
    }

    /**
     * @param  Service  $service
     * @param  array<string, mixed>  $spec
     * @return Target|string|null
     */
    private function appTarget(ImportItem $item, array $service, array $spec): array|string|null
    {
        $port = is_int($spec['port'] ?? null) ? $spec['port'] : null;
        $alias = (string) $item->service;
        $domains = [];
        foreach (self::enabled($service['domains']) as $domain) {
            $at = $domain['port'] ?? $port;
            if (! is_int($at)) {
                return self::say('Stays on Dokploy when the domains switch: ServerOS doesn’t know the port :host goes to.', ['host' => strtolower($domain['host'])]);
            }
            $domains[] = self::routeOf($domain, $at, $alias);
        }
        if ($domains === []) {
            return null;
        }

        return [
            'item' => $item,
            'domains' => $domains,
            'joined' => ($spec['network'] ?? null) === self::NETWORK,
            'rejoin' => [...$spec, 'network' => self::NETWORK],
            // The daemon names an app on its network after the app, which it can't change; its release containers are serveros-<app>-<commit>.
            'own' => '^serveros-'.self::ere($alias).'-[0-9a-f]{7,12}(-b)?\.'.self::ere(self::NETWORK).'\.?$',
            // Docker's bridge when it had none set.
            'from' => ['network' => is_string($spec['network'] ?? null) ? $spec['network'] : null],
            // Its containers, by the daemon's label, and the name its routes use on Dokploy's network.
            'reach' => [['labels' => ['com.serveros.app='.$alias], 'alias' => $alias]],
        ];
    }

    /**
     * A Compose app's services with domains join Dokploy's network too, each
     * next to its own and under a name of ServerOS's own there, which no
     * service of Dokploy's has.
     *
     * @param  Service  $service
     * @param  array<string, mixed>  $spec
     * @return Target|string|null
     */
    private function composeTarget(Import $import, ImportItem $item, array $service, array $spec): array|string|null
    {
        $file = $spec['files']['compose.yaml'] ?? null;
        try {
            $compose = is_string($file) ? Yaml::parse($file) : null;
        } catch (ParseException) {
            $compose = null;
        }
        $domains = [];
        $joined = true;
        $reach = [];
        $original = $compose;
        // Each service's networks as they were, and Dokploy's network at the top, as a list of the one value or none.
        $from = ['services' => [], 'top' => is_array($original['networks'] ?? null) && array_key_exists(self::NETWORK, $original['networks']) ? [$original['networks'][self::NETWORK]] : []];
        foreach (self::enabled($service['domains']) as $domain) {
            $web = $domain['service'];
            if (! is_string($web) || ! is_array($compose) || ! is_array($compose['services'][$web] ?? null)) {
                return self::say('Stays on Dokploy when the domains switch: ServerOS can’t find the service :name in its Compose file.', ['name' => (string) ($web ?? '?')]);
            }
            if (! is_int($domain['port'])) {
                return self::say('Stays on Dokploy when the domains switch: ServerOS doesn’t know the port :host goes to.', ['host' => strtolower($domain['host'])]);
            }
            $alias = self::composeAlias($import->id, (string) $item->service, $web);
            $domains[] = self::routeOf($domain, $domain['port'], $alias);
            $networks = $compose['services'][$web]['networks'] ?? null;
            $own = is_array($networks) ? (array_is_list($networks) ? array_fill_keys($networks, null) : $networks) : ['default' => null];
            // Joined means the name the routes use, on Dokploy's network as it is, not one of the stack's own.
            if (self::composeJoined($import, $item, $compose, $web)) {
                continue;
            }
            $joined = false;
            $reach[$web] = ['labels' => ['com.docker.compose.project=serveros-'.$item->service, 'com.docker.compose.service='.$web], 'alias' => $alias];
            $from['services'][$web] ??= is_array($original) && array_key_exists('networks', $original['services'][$web]) ? [$original['services'][$web]['networks']] : [];
            $aliases = array_values(array_unique([...(array) ($own[self::NETWORK]['aliases'] ?? []), $alias]));
            $compose['services'][$web]['networks'] = [...$own, self::NETWORK => [...(is_array($own[self::NETWORK] ?? null) ? $own[self::NETWORK] : []), 'aliases' => $aliases]];
            $compose['networks'] = [...(is_array($compose['networks'] ?? null) ? $compose['networks'] : []), self::NETWORK => ['external' => true]];
        }
        if ($domains === []) {
            return null;
        }
        $rejoined = Yaml::dump($compose, 8, 2, Yaml::DUMP_NULL_AS_TILDE);

        return [
            'item' => $item,
            'domains' => $domains,
            'joined' => $joined,
            'rejoin' => [...$spec, 'files' => ['compose.yaml' => $rejoined], 'commit' => sha1("dokploy-compose\n".$rejoined)],
            // Compose names the stack's containers serveros-<app>-<service>-<n>.
            'own' => '^serveros-'.self::ere((string) $item->service).'-[a-z0-9_.-]+-[0-9]+\.'.self::ere(self::NETWORK).'\.?$',
            'from' => $from,
            // Each service with a domain that isn't on Dokploy's network, by Compose's labels, and its name there.
            'reach' => array_values($reach),
        ];
    }

    /** A name as it is in an extended regular expression, which the scripts' grep -E and preg_match both read. */
    private static function ere(string $name): string
    {
        return addcslashes($name, '.[]()*+?{}|^$\\');
    }

    /**
     * A Compose service's name on Dokploy's network: the import's own, and a DNS label at most. Making the app's and
     * the service's names fit a label can make two look alike (api_v1 and api-v1, or app a-b's service c and app a's
     * service b-c), and Traefik would send either's domains to both, so a hash of the two as they are keeps each its own.
     */
    public static function composeAlias(int $import, string $app, string $web): string
    {
        $hash = sha1("{$app}/{$web}");
        $alias = "serveros-{$import}-{$app}-".strtolower((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $web)).'-'.substr($hash, 0, 8);

        return strlen($alias) <= 63 ? $alias : "serveros-{$import}-".substr($hash, 0, 16);
    }

    /**
     * A domain's route: its certificate as Dokploy has it (Let's Encrypt,
     * the resolver it names for a custom one, or none set, which leaves
     * Traefik's entry point to choose, as Dokploy's route does).
     *
     * @param  Domain  $domain
     * @return Route
     */
    private static function routeOf(array $domain, int $port, string $alias): array
    {
        $tls = match ($domain['certificate'] ?? 'letsencrypt') {
            'letsencrypt' => ['certResolver' => 'letsencrypt'],
            'custom' => isset($domain['certResolver']) ? ['certResolver' => (string) $domain['certResolver']] : null,
            default => null,
        };

        return ['host' => strtolower($domain['host']), 'path' => $domain['path'], 'port' => $port, 'https' => $domain['https'], 'alias' => $alias, 'tls' => $domain['https'] ? $tls : null];
    }

    /** Checks Traefik's routes and the copies once every app is on Dokploy's network, adopting Traefik first when it has to. */
    private function route(Import $import, User $user, bool $adopted = false): void
    {
        // Run when the apps' joins finish too, so the machine may have gone, or left the workspace, since the switch began.
        try {
            $machine = $this->machine($import);
        } catch (RuntimeException $e) {
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $e->getMessage()]);

            return;
        }
        $traefik = self::traefik($machine);
        if ($traefik === null) {
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => __('Dokploy’s Traefik isn’t running on :machine, so there’s nothing to switch through.', ['machine' => $machine->name])]);

            return;
        }
        if (! $adopted && ($traefik['details']['managed'] ?? null) !== 'true') {
            try {
                $job = $this->queue->queue($machine, $user, 'adopt', ['type' => 'adopt', 'service' => (string) $traefik['key'], 'dry_run' => false], (string) $traefik['key']);
            } catch (RuntimeException $e) {
                $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $e->getMessage()]);

                return;
            }
            $import->forceFill(['switch_state' => 'adopting', 'switch_job_id' => $job->id])->save();
            $this->settle($job);

            return;
        }

        $targets = $this->targets($import, $machine);
        $checks = array_sum(array_map(fn (array $t) => count($t['domains']), $targets));
        try {
            // Nothing changes yet: Traefik's routes are read, each copy asked straight from its container (up to
            // 15 seconds), and each domain through Traefik as it's served now (up to 8 more).
            $this->exec($import, $user, $machine, 'checking', self::checkCommand(), ['PROBES' => self::probes($import, $targets, 'check'), 'LIMIT' => (string) (30 + $checks * 30)], 60 + $checks * 30);
        } catch (RuntimeException $e) {
            // Nothing was written, so Dokploy still serves every domain; Switch domains can run again.
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $e->getMessage()]);
        }
    }

    /**
     * Traefik's routes and the copies are checked: apps Traefik does more
     * for stay on Dokploy, and if every copy answered, the routes go in for
     * the rest.
     *
     * @param  list<string>  $output
     */
    private function checked(Import $import, DaemonJob $job, ?User $user, bool $ok, array $output, ?string $note): void
    {
        $machine = $import->machine;
        if (! $ok || $user === null || $machine === null) {
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $note ?? __('ServerOS couldn’t check Traefik’s routes.')], $job, 'checking');

            return;
        }
        if (! self::owns($import, $machine)) {
            // It moved to another workspace since the check went out: nothing is written there.
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => self::movedAway($machine)], $job, 'checking');

            return;
        }
        if (in_array('@api none', $output, true)) {
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => __('Traefik’s API didn’t answer, so ServerOS can’t see the routes it would go ahead of. Turn its API on (api.insecure in Traefik’s settings), or leave the domains on Dokploy.')], $job, 'checking');

            return;
        }
        $decided = $this->decide($import, $machine, $output);
        $failures = $decided['failures'];
        if ($failures === [] && $decided['targets'] === []) {
            $failures[] = __('Every app stays on Dokploy. Each one’s row says why.');
        }
        // Taken off the check, only while it still waits on it: a switch back since keeps it.
        if (! $this->record($import, $job, 'checking', $failures === [] ? ['switch_job_id' => null] : ['switch_job_id' => null, 'switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => implode("\n", $failures)])) {
            return;
        }
        foreach ($decided['held'] as $key => $why) {
            $import->items()->where('key', $key)->update(['route_state' => 'held', 'route_note' => mb_substr($why, 0, 1000)]);
        }
        if ($failures !== []) {
            $this->released($import);
            $this->leave($import, $user);

            return;
        }
        $import->items()->whereKey(array_map(fn (array $t) => $t['item']->id, $decided['targets']))->update(['route_state' => 'sent']);
        $checks = array_sum(array_map(fn (array $t) => count($t['domains']), $decided['targets']));
        // Routes named afresh each time: Traefik showing them proves it has read this file, not the one before.
        $run = Str::lower(Str::random(6));
        try {
            // Each domain gets up to 15 seconds straight from its copy, and as long through Traefik, with room for Traefik to read the file.
            $this->exec($import, $user, $machine, 'switching', self::switchCommand(), [
                ...self::files($import),
                'MODE' => 'switch',
                'ROUTES' => self::routes($import, $decided['targets'], $run),
                'PROBES' => self::probes($import, $decided['targets'], $run, $decided['before']),
                'LIMIT' => (string) (60 + $checks * 35),
            ], 90 + $checks * 35);
        } catch (RuntimeException $e) {
            // Nothing was written, so the domains are where they were.
            $import->items()->where('route_state', 'sent')->update(['route_state' => 'ready']);
            $this->end($import, ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $e->getMessage()]);
        }
    }

    /**
     * What the check found, and so what switches: apps whose routes in
     * Traefik have more on them than Dokploy's own, whose host has another
     * route, or whose name on Dokploy's network another service answers to
     * as well, stay on Dokploy; a copy that didn't answer, or answered worse
     * than the domain does now (worse()), fails the switch.
     *
     * @param  list<string>  $output
     * @return array{targets: list<Target>, held: array<string, string>, failures: list<string>, before: array<string, string>}
     */
    private function decide(Import $import, Machine $machine, array $output): array
    {
        // Every router Traefik has, HTTP and TCP, or false when either list didn't come back whole.
        $routers = [];
        $read = [];
        $dns = [];
        $direct = [];
        $served = [];
        foreach ($output as $line) {
            $parts = explode(' ', $line, 3);
            if (in_array($parts[0], ['@routers', '@tcp'], true)) {
                $found = json_decode(substr($line, strlen($parts[0]) + 1), true);
                $read[$parts[0]] = true;
                $routers = is_array($found) && $routers !== false
                    ? [...$routers, ...array_map(fn ($r) => is_array($r) ? [...$r, 'tcp' => $parts[0] === '@tcp'] : $r, $found)]
                    : false;
            } elseif ($parts[0] === '@dns' && isset($parts[1], $parts[2])) {
                $dns[$parts[1]][] = $parts[2];
            } elseif ($parts[0] === '@direct' && preg_match('/^@direct (\S+) (\d+) (\S+) (\S+) (\d{3}|none)$/', $line, $m) === 1) {
                $direct["{$m[1]}:{$m[2]} {$m[3]}{$m[4]}"] = $m[5];
            } elseif ($parts[0] === '@before' && preg_match('/^@before (\S+) (\S+) (\d{3}|none)$/', $line, $m) === 1) {
                $served["{$m[1]} {$m[2]}"] = $m[3];
            }
        }
        if (count($read) !== 2) {
            $routers = false;
        }

        $snapshot = $import->snapshot ?? [];
        $services = self::services($snapshot);
        $databases = self::movedDatabases($import->items()->whereNotNull('service')->orderBy('id')->get()->all());
        $plan = $this->plan($import, $machine);
        $candidates = [];
        foreach ($plan['targets'] as $target) {
            $candidates[$target['item']->key] = $target;
        }
        $snapshotHeld = $plan['held'];
        $held = [];
        // A copy that has run out of time since the switch began, or failed since, stops it as it would have at the start.
        $failures = $plan['copy'] === [] ? [] : [$this->copyFirst($import, $plan['copy'])];
        $others = [];
        do {
            $before = count($candidates);
            // Every path each host serves from an app that's switching.
            $switching = [];
            foreach ($candidates as $key => $target) {
                foreach ($target['domains'] as $route) {
                    $switching[$route['host']][$route['path']] = ['key' => $key, 'route' => $route];
                }
            }
            foreach ($candidates as $key => $target) {
                $why = $this->traefikHold($import, $target, $routers, $dns, $switching, $others);
                if ($why !== null) {
                    $held[$key] = $why;
                    unset($candidates[$key]);
                }
            }
            [$candidates, $wholeHeld] = self::wholeHosts($services, $candidates, [...$snapshotHeld, ...$held], $others);
            // An app Traefik holds keeps the apps that share a database with it there too.
            [$candidates, $wholeHeld] = self::together($snapshot, $databases, $candidates, $wholeHeld);
            $held = array_diff_key($wholeHeld, $snapshotHeld);
        } while (count($candidates) !== $before);

        // What Traefik shows, or the snapshot read again since the switch began, can hold an app that's switched now.
        if (($drops = $this->dropsLive($import, array_values($candidates), [...$snapshotHeld, ...$held])) !== null) {
            $failures[] = $drops;
        }
        foreach ($candidates as $target) {
            if (($dns[$target['domains'][0]['alias']][0] ?? 'none') === 'none') {
                $failures[] = __(':name isn’t on Dokploy’s network, so Traefik can’t reach it. Nothing switched.', ['name' => $target['domains'][0]['alias']]);
            }
        }
        $silent = [];
        foreach ($candidates as $target) {
            foreach ($target['domains'] as $route) {
                $domain = $route['host'].($route['path'] === '/' ? '' : $route['path']);
                $code = $direct["{$route['alias']}:{$route['port']} {$route['host']}{$route['path']}"] ?? 'none';
                $was = $served["{$route['host']} {$route['path']}"] ?? 'none';
                if ($code === 'none') {
                    $silent[] = $domain;
                } elseif (self::worse($code, $was)) {
                    $failures[] = (int) $was >= 100 && (int) $was < 400
                        ? __(':host answers :before now, and answered :code from ServerOS’s copy, so nothing switched.', ['host' => $domain, 'before' => $was, 'code' => $code])
                        : __(':host answered :code from ServerOS’s copy, so nothing switched.', ['host' => $domain, 'code' => $code]);
                }
            }
        }
        if ($silent !== []) {
            $failures[] = __(':hosts didn’t answer from ServerOS’s copy, so nothing switched.', ['hosts' => implode(', ', array_unique($silent))]);
        }

        return ['targets' => array_values($candidates), 'held' => $held, 'failures' => array_values(array_unique($failures)), 'before' => $served];
    }

    /**
     * Whether a copy's answer is worse than what the domain answers now,
     * through Traefik: a server error (5xx) always is, and so is an error
     * (4xx) where the domain answers without one now. The scripts' fine()
     * is the same rule.
     */
    private static function worse(string $code, string $before): bool
    {
        return (int) $code >= 500 || ((int) $code >= 400 && (int) $before >= 100 && (int) $before < 400);
    }

    /**
     * Why Traefik shows an app should stay on Dokploy: a route for one of
     * its hosts that isn't Dokploy's plain one for a path that's switching
     * (another path, a rule or entry point of its own, a TCP route, or one
     * that outranks ServerOS's), a route on its entry points that isn't
     * tied to hosts (a path alone, a pattern, a negation) and so may take
     * some of its requests, middlewares or certificate settings on
     * Dokploy's route that ServerOS's wouldn't have, or another service
     * answering to its name on Dokploy's network.
     *
     * @param  Target  $target
     * @param  array<mixed>|false  $routers
     * @param  array<string, list<string>>  $dns
     * @param  array<string, array<string, array{key: string, route: Route}>>  $switching
     * @param  array<string, list<array{path: string, route: string}>>  $others  collects the routes that belong to nothing switching
     */
    private function traefikHold(Import $import, array $target, array|false $routers, array $dns, array $switching, array &$others): ?string
    {
        foreach ($target['domains'] as $route) {
            $host = $route['host'];
            if ($routers === false) {
                return self::say('Stays on Dokploy when the domains switch: ServerOS couldn’t read Traefik’s routes for :host.', ['host' => $host]);
            }
            foreach ($routers as $router) {
                // A router with a warning still serves; only a disabled one doesn't.
                if (! is_array($router) || ($router['provider'] ?? null) === 'internal' || self::ownRoute($import, $router)
                    || ($router['status'] ?? 'enabled') === 'disabled') {
                    continue;
                }
                $rule = (string) ($router['rule'] ?? '');
                $name = (string) ($router['name'] ?? '?');
                $hosts = self::ruleHosts($rule);
                if ($hosts !== null && ! in_array($host, $hosts, true)) {
                    continue;
                }
                if ($hosts === null) {
                    // One on other entry points only (another port) never sees the domain's requests.
                    $on = (array) ($router['using'] ?? $router['entryPoints'] ?? []);
                    if ($on !== [] && array_intersect($on, ['web', 'websecure']) === []) {
                        continue;
                    }
                    $others[$host][] = ['path' => '?', 'route' => $name];

                    return self::say('Stays on Dokploy when the domains switch: Traefik’s route :route isn’t tied to a host, so it could take requests for :host.', ['host' => $host, 'route' => $name]);
                }
                $shape = preg_match('/^Host\(`([^`]+)`\)(?: && PathPrefix\(`([^`]+)`\))?$/', $rule, $m) === 1 && strtolower($m[1]) === $host;
                $path = $shape ? ($m[2] ?? '/') : null;
                $owner = $path === null ? null : ($switching[$host][$path] ?? null);
                if (($router['tcp'] ?? false) || $owner === null || (int) ($router['priority'] ?? 0) >= self::PRIORITY) {
                    $others[$host][] = ['path' => $path ?? '?', 'route' => $name];

                    return self::say('Stays on Dokploy when the domains switch: Traefik has another route for :host (:route).', ['host' => $host, 'route' => $name]);
                }
                if ($owner['key'] !== $target['item']->key) {
                    continue;
                }
                $mine = $owner['route'];
                $entry = (array) ($router['entryPoints'] ?? []);
                if (array_diff($entry, ['web', 'websecure']) !== [] || (in_array('websecure', $entry, true) && ! $mine['https'])) {
                    return self::say('Stays on Dokploy when the domains switch: :host comes in on its own entry point (:name).', ['host' => $host, 'name' => implode(', ', $entry)]);
                }
                // Dokploy's own redirect to https, on an https domain's plain route, is the one ServerOS's routes have too.
                $middlewares = array_values(array_diff((array) ($router['middlewares'] ?? []), $mine['https'] ? ['redirect-to-https@file'] : []));
                if ($middlewares !== []) {
                    return self::say('Stays on Dokploy when the domains switch: Traefik runs middlewares for :host (:names).', ['host' => $host, 'names' => implode(', ', $middlewares)]);
                }
                // Traefik shows a route's TLS with its default options named; ServerOS's routes have those too.
                $tls = array_filter(is_array($router['tls'] ?? null) ? $router['tls'] : [], fn ($v, $k) => ! ($k === 'options' && in_array($v, ['default', 'default@internal'], true)), ARRAY_FILTER_USE_BOTH);
                if (in_array('websecure', $entry, true) && (($tls['certResolver'] ?? null) !== ($mine['tls']['certResolver'] ?? null) || array_diff_key($tls, ['certResolver' => true]) !== [])) {
                    return self::say('Stays on Dokploy when the domains switch: Traefik’s certificate settings for :host aren’t the ones Dokploy keeps.', ['host' => $host]);
                }
                // TLS with no resolver (tls: {}) serves a certificate kept in Traefik. ServerOS's route has no TLS of its
                // own then, so it wouldn't be the one to answer HTTPS, however its check went.
                if (in_array('websecure', $entry, true) && is_array($router['tls'] ?? null) && $mine['tls'] === null) {
                    return self::say('Stays on Dokploy when the domains switch: Traefik serves :host with a certificate it keeps, which ServerOS’s route wouldn’t.', ['host' => $host]);
                }
            }
            // Its name on Dokploy's network leads to its own containers only.
            foreach ($dns[$route['alias']] ?? [] as $answer) {
                [, $ptr] = explode(' ', $answer.' ', 2);
                if ($answer !== 'none' && preg_match('~'.$target['own'].'~', trim($ptr)) !== 1) {
                    return self::say('Stays on Dokploy when the domains switch: another service on Dokploy’s network answers to :name too.', ['name' => $route['alias']]);
                }
            }
        }

        return null;
    }

    /**
     * Whether a router Traefik shows is one this import's route file has,
     * as routes() names them: an HTTP router from the file provider, named
     * for this import, a run and a domain, that sends to the service of the
     * same name. Anything else named like it (a container's label, another
     * import's file, a TCP router) is weighed like any other route, since a
     * login or rule on it would be lost under ServerOS's routes.
     *
     * @param  array<mixed>  $router
     */
    private static function ownRoute(Import $import, array $router): bool
    {
        return ($router['provider'] ?? null) === 'file' && ! ($router['tcp'] ?? false)
            && preg_match('/^(serveros-import-'.$import->id.'-[a-z0-9]{6}-\d+)-(?:web|websecure)@file$/', (string) ($router['name'] ?? ''), $m) === 1
            && in_array($router['service'] ?? null, [$m[1], "{$m[1]}@file"], true);
    }

    /**
     * The only hosts a Traefik rule can match, lower case, or null when it
     * may match others too: a branch held to no Host() or HostSNI() (a path
     * alone, a header), a pattern (HostRegexp(), HostSNI(`*`)), a negation,
     * or a rule this can't read. A host outside the list is one the router
     * can't take; patterns aren't tried against it, so one always counts.
     *
     * @return list<string>|null
     */
    private static function ruleHosts(string $rule): ?array
    {
        // Strings (in backticks, or double quotes without escapes), matcher names, parentheses, commas, &&, || and !.
        $tokens = [];
        $at = 0;
        while (preg_match('/\G\s*(`[^`]*`|"[^"\\\\]*"|\w+|&&|\|\||[(),!])/', $rule, $m, 0, $at) === 1) {
            $tokens[] = $m[1];
            $at += strlen($m[0]);
        }
        if ($tokens === [] || trim(substr($rule, $at)) !== '') {
            return null;
        }

        $i = 0;
        $bad = false;
        $hosts = self::ruleEither($tokens, $i, $bad);

        return $bad || $i !== count($tokens) ? null : $hosts;
    }

    /**
     * ruleHosts() for the part of a rule from token $i on: branches joined
     * by ||, which is held to hosts only when each branch is. $bad is set
     * when it isn't a rule.
     *
     * @param  list<string>  $tokens
     * @return list<string>|null
     */
    private static function ruleEither(array $tokens, int &$i, bool &$bad): ?array
    {
        $hosts = self::ruleBoth($tokens, $i, $bad);
        while (! $bad && ($tokens[$i] ?? '') === '||') {
            $i++;
            $part = self::ruleBoth($tokens, $i, $bad);
            $hosts = $hosts === null || $part === null ? null : array_values(array_unique([...$hosts, ...$part]));
        }

        return $hosts;
    }

    /**
     * ruleHosts() for matchers joined by && from token $i on: held to the
     * hosts they share, so to any one of them that's held. A negated one
     * (!) holds nothing.
     *
     * @param  list<string>  $tokens
     * @return list<string>|null
     */
    private static function ruleBoth(array $tokens, int &$i, bool &$bad): ?array
    {
        $hosts = null;
        while (true) {
            $negated = false;
            while (($tokens[$i] ?? '') === '!') {
                $negated = true;
                $i++;
            }
            $token = $tokens[$i++] ?? '';
            $part = null;
            if ($token === '(') {
                $part = self::ruleEither($tokens, $i, $bad);
                $bad = $bad || ($tokens[$i++] ?? '') !== ')';
            } elseif (preg_match('/^\w+$/', $token) === 1) {
                $bad = ($tokens[$i] ?? '') !== '(';
                $i++;
                $args = [];
                while (! $bad) {
                    $arg = $tokens[$i++] ?? '';
                    $bad = ! in_array($arg[0] ?? '', ['`', '"'], true);
                    $args[] = rtrim(strtolower(substr($arg, 1, -1)), '.');
                    if (($tokens[$i] ?? '') !== ',') {
                        break;
                    }
                    $i++;
                }
                $bad = $bad || ($tokens[$i++] ?? '') !== ')';
                $part = match (strtolower($token)) {
                    'host', 'hostheader' => $args,
                    'hostsni' => in_array('*', $args, true) ? null : $args,
                    default => null,
                };
            } else {
                $bad = true;
            }
            $part = $negated ? null : $part;
            $hosts = $hosts === null ? $part : ($part === null ? $hosts : array_values(array_intersect($hosts, $part)));
            if ($bad || ($tokens[$i] ?? '') !== '&&') {
                return $hosts;
            }
            $i++;
        }
    }

    /**
     * The routes went in and were checked, or weren't, or the job stopped
     * without saying: then a check of what's in Traefik follows, since the
     * script may still have run on.
     *
     * @param  list<string>  $output
     */
    private function written(Import $import, DaemonJob $job, ?User $user, array $output, ?string $note): void
    {
        $from = (string) $import->switch_state;
        $live = self::liveLine($output);
        if ($live === null || $live === 'unknown') {
            // Stopped (a cancel, a timeout, a restart) before it said: it may still run in Traefik's container.
            if (! $this->record($import, $job, $from, ['switch_job_id' => null])) {
                return;
            }
            if ($from === 'switching' && $user !== null && $import->machine !== null) {
                try {
                    $this->exec($import, $user, $import->machine, 'settling', self::switchCommand(), [
                        ...self::files($import),
                        'MODE' => 'settle',
                        'ROUTES' => (string) ($job->command['job']['env']['ROUTES'] ?? ''),
                        'PROBES' => (string) ($job->command['job']['env']['PROBES'] ?? ''),
                        'LIMIT' => (string) ($job->command['job']['env']['LIMIT'] ?? '120'),
                    ], 2 * (int) ($job->command['job']['timeout_secs'] ?? 300) + 60);

                    return;
                } catch (RuntimeException $e) {
                    // The machine can't be asked now: what Traefik has is unknown.
                    $note = trim(($note ?? '')."\n".$e->getMessage());
                }
            }
            $import->items()->where('route_state', 'sent')->update(['routed' => true]);
            $import->forceFill([
                'switch_state' => 'switched',
                'switch_note' => __('It stopped partway, so ServerOS’s routes may still be in Traefik. Switch back, or switch the domains again.').($note !== null ? "\n".$note : ''),
                'switched_at' => $import->switched_at ?? now(),
            ])->save();

            return;
        }

        $set = [
            'switch_state' => $live === 'none' ? 'failed' : 'switched',
            'switch_note' => $from === 'settling' && $live === 'none'
                ? __('It stopped partway. None of ServerOS’s routes are in Traefik, so Dokploy serves every domain.')
                : $note,
            'switched_at' => match ($live) {
                'new' => now(),
                'none' => null,
                default => $import->switched_at ?? now(),
            },
        ];
        if (! $this->record($import, $job, $from, $set)) {
            return;
        }
        // Routed now: these routes' apps, the ones from before's (kept as they were), or none.
        if ($live !== 'prev') {
            $import->items()->update(['routed' => false]);
        }
        if ($live === 'new') {
            $import->items()->where('route_state', 'sent')->update(['routed' => true]);
        } else {
            $import->items()->where('route_state', 'sent')->update(['route_state' => 'ready']);
        }
        Activity::system($import->workspace_id, $live === 'new' ? 'import.switched' : 'import.switch_failed', $import->label, $import->machine, array_filter([
            'note' => $live === 'new' ? end($output) : null,
            'kept' => $live === 'prev' ? true : null,
        ]));
        if ($live === 'none') {
            $this->released($import);
        }
        // Apps that joined and aren't routed now (held at the check, or the switch didn't go ahead) leave again.
        $this->leave($import, $user ?? $import->user);
    }

    /** @param  list<string>  $output */
    private function reverted(Import $import, DaemonJob $job, bool $ok, array $output, ?string $note): void
    {
        // A revert that didn't run leaves domains that were on ServerOS there.
        if (! $ok) {
            // Dokploy's apps didn't answer for some: the routes stayed in, and the person says what to do.
            if (($silent = self::silent($output)) !== []) {
                $note = self::say('Nothing changed. Dokploy doesn’t answer for :domains, so they’d stop working if they switched back. Start those apps in Dokploy, then switch back again, or keep the domains on ServerOS.', ['domains' => implode(', ', $silent)]);
            }
            // Docker's word that the container went (Dokploy started a new Traefik since the scan): Switch back scans again first.
            if (preg_match('/no such container/i', implode("\n", [...$output, (string) ($job->error['message'] ?? '')])) === 1) {
                $note = __('Dokploy’s Traefik changed on :machine as ServerOS switched back, so nothing changed. Switch back again: it looks for the new one first.', ['machine' => (string) $import->machine?->name]);
            }
            $this->record($import, $job, 'reverting', ['switch_state' => $this->kept($import) ? 'switched' : 'failed', 'switch_note' => $note]);

            return;
        }
        if ($this->record($import, $job, 'reverting', ['switch_state' => 'reverted', 'switch_note' => $note, 'switched_at' => null])) {
            $import->items()->update(['routed' => false]);
            $this->released($import);
            $this->leave($import, $job->user ?? $import->user);
        }
    }

    /**
     * Puts each app a switch joined to Dokploy's network back on the network
     * it had, once nothing routes to it: on Dokploy's, its env's names of
     * Dokploy's services lead to Dokploy's, and Dokploy's services reach it
     * by its short name (web, api). After a switch back, and after a switch
     * that ends, for every app it didn't route: one that failed, was held,
     * or switched nothing. Each redeploys from its latest deploy, with only
     * that changed. One still joining leaves once it has (joined()).
     */
    private function leave(Import $import, ?User $user): void
    {
        $machine = $import->machine;
        if ($machine === null || $user === null) {
            return;
        }
        if (! self::owns($import, $machine)) {
            // Nothing is sent to another workspace's machine: Switch back takes them off once it's back in this one.
            // A switch that ended for it has said already that the machine moved.
            if ($import->switch_state === 'reverted') {
                $import->forceFill(['switch_note' => trim(($import->switch_note ?? '')."\n".__(':machine isn’t in this workspace any more, so the apps stay on Dokploy’s network.', ['machine' => $machine->name]))])->save();
            }

            return;
        }
        foreach ($import->items()->whereNotNull('route_from')->whereNotNull('service')->where('routed', false)->orderBy('id')->get() as $item) {
            $running = in_array($item->route_state, ['leaving', 'joining'], true) && $item->route_job_id !== null ? DaemonJob::query()->find($item->route_job_id) : null;
            if ($running !== null && self::mayRun($running)) {
                continue;
            }
            // Why the check held it stays on its row.
            $held = $item->route_state === 'held';
            // After a switch that ended, an app held, or that couldn't join, stays marked so; a switch back starts afresh.
            $kept = $import->switch_state !== 'reverted' && in_array($item->route_state, ['held', 'failed'], true) ? $item->route_state : null;
            $spec = Placement::latestDeploy($machine, (string) $item->service)?->command['job'] ?? null;
            $left = is_array($spec) ? self::unjoined((array) $item->route_from, $spec) : null;
            if ($left === null) {
                // Off Dokploy's network already (deployed elsewhere since), or nothing to go back to.
                $item->forceFill(['route_from' => null, 'route_state' => $kept, 'route_job_id' => null])->save();

                continue;
            }
            try {
                // Marked as a switch back's: it goes ahead without a plan, as clean-up.
                $job = $this->queue->deploy($machine, $user, $left, trigger: self::BACK);
            } catch (RuntimeException $e) {
                $this->leaveFailed($import, $item, $e->getMessage());

                continue;
            }
            $item->forceFill(['route_state' => 'leaving', 'route_job_id' => $job->id, 'route_note' => $held ? $item->route_note : null])->save();
            $this->settle($job);
        }
    }

    /**
     * A deploy spec with the network an app had before a switch joined it
     * to Dokploy's ($from), or null when it isn't on Dokploy's network now.
     * Also what a handoff deploys each app with: ServerOS's proxy doesn't
     * reach it through Dokploy's network.
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>|null
     */
    public static function unjoined(array $from, array $spec): ?array
    {
        if (! isset($from['services'])) {
            if (($spec['network'] ?? null) !== self::NETWORK) {
                return null;
            }
            $left = $spec;
            unset($left['network']);

            return is_string($from['network'] ?? null) ? [...$left, 'network' => $from['network']] : $left;
        }
        $file = $spec['files']['compose.yaml'] ?? null;
        try {
            $compose = is_string($file) ? Yaml::parse($file) : null;
        } catch (ParseException) {
            return null;
        }
        if (! is_array($compose)) {
            return null;
        }
        $was = $compose;
        foreach ((array) $from['services'] as $web => $networks) {
            if (! is_array($compose['services'][$web] ?? null)) {
                continue;
            }
            if ($networks === [] || ! is_array($networks)) {
                unset($compose['services'][$web]['networks']);
            } else {
                $compose['services'][$web]['networks'] = $networks[0];
            }
        }
        $top = (array) ($from['top'] ?? []);
        if ($top === []) {
            if (is_array($compose['networks'] ?? null)) {
                unset($compose['networks'][self::NETWORK]);
                if ($compose['networks'] === []) {
                    unset($compose['networks']);
                }
            }
        } else {
            $compose['networks'] = [...(is_array($compose['networks'] ?? null) ? $compose['networks'] : []), self::NETWORK => $top[0]];
        }
        if ($compose === $was) {
            return null;
        }
        $left = Yaml::dump($compose, 8, 2, Yaml::DUMP_NULL_AS_TILDE);

        return [...$spec, 'files' => [...(array) ($spec['files'] ?? []), 'compose.yaml' => $left], 'commit' => sha1("dokploy-compose\n".$left)];
    }

    /** A deploy taking an app off Dokploy's network again finished. */
    private function left(ImportItem $item, DaemonJob $job): void
    {
        $done = ImportItem::query()->whereKey($item->id)->where('route_job_id', $job->id)->where('route_state', 'leaving');
        if ($job->state === 'succeeded') {
            // One the check held keeps saying why (leave() kept its note).
            $done->update(['route_state' => $item->route_note !== null ? 'held' : null, 'route_job_id' => null, 'route_from' => null, 'updated_at' => now()]);

            return;
        }
        if ((clone $done)->exists()) {
            $this->leaveFailed($item->import, $item, is_string($job->error['message'] ?? null) ? $job->error['message'] : __('Its deploy didn’t finish.'));
        }
    }

    /** Says on the import that an app is still on Dokploy's network, and why: Switch back tries again. */
    private function leaveFailed(Import $import, ImportItem $item, string $why): void
    {
        $note = __(':app is still on Dokploy’s network: :why Switch back again to take it off.', ['app' => (string) $item->service, 'why' => rtrim($why, '.').'.']);
        $item->forceFill(['route_state' => 'failed', 'route_job_id' => null, 'route_note' => mb_substr($note, 0, 1000)])->save();
        $import->refresh()->forceFill(['switch_note' => trim(($import->switch_note ?? '')."\n".$note)])->save();
    }

    /** Whether apps a switch joined to Dokploy's network are still on it, after a switch back, and none is leaving it now. */
    public function joinedStill(Import $import): bool
    {
        return $import->switch_state === 'reverted' && $import->items()->whereNotNull('route_from')->exists() && ! $this->leaving($import);
    }

    /** Whether an app is leaving Dokploy's network now: its deploy back to the network it had may still run. */
    public function leaving(Import $import): bool
    {
        return $import->items()->whereNotNull('route_from')->where('route_state', 'leaving')->get()
            ->contains(fn (ImportItem $item) => ($job = DaemonJob::query()->find($item->route_job_id)) !== null && self::mayRun($job));
    }

    /**
     * Why an import switched back can't be discarded yet, or null. Its record
     * is what lets go of Dokploy's Traefik (imports:tidy asks again until the
     * machine says it did, unless another import on the machine holds it too)
     * and what Switch back takes each app off Dokploy's network with. Nothing
     * is sent to a machine that's gone or in another workspace now, so there's
     * nothing left to do there.
     */
    public static function unfinished(Import $import): ?string
    {
        $machine = $import->machine;
        if ($machine === null || ! self::owns($import, $machine)) {
            return null;
        }
        if ($import->switch_adopted && ! Import::query()->where('machine_id', $machine->id)->whereKeyNot($import->id)->where('switch_adopted', true)->exists()) {
            return __('ServerOS hasn’t let go of Dokploy’s Traefik yet. It does once no domains on the machine are switched. Discard it after that.');
        }
        if ($import->items()->whereNotNull('route_from')->whereNotNull('service')->exists()) {
            return __('Some apps are still on Dokploy’s network. Switch back to take them off, or wait while they leave it, then discard it.');
        }

        return null;
    }

    /**
     * Why the machine can't move to another workspace or be removed now, or
     * null. An import of its workspace whose domains are, or may be, switched
     * has routes in its Traefik that only that import can take out, and one
     * switched back but unfinished is what lets go of Traefik and takes its
     * apps off Dokploy's network. Moved, the import can't reach it; removed,
     * the import loses it. Callers ask inside a transaction: the imports'
     * rows are locked, as a switch takes them to start.
     */
    public static function holdsMachine(Machine $machine): ?string
    {
        $imports = Import::query()->where('machine_id', $machine->id)->where('workspace_id', $machine->workspace_id)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($imports as $import) {
            if (self::live($import)) {
                return __(':machine serves domains the import from :label switched to ServerOS. Switch them back on the import first.', ['machine' => $machine->name, 'label' => $import->label]);
            }
        }
        foreach ($imports as $import) {
            if (self::unfinished($import) !== null) {
                return __('The import from :label hasn’t finished switching back on :machine. Wait for it to finish, or switch back again, first.', ['machine' => $machine->name, 'label' => $import->label]);
            }
        }

        return null;
    }

    /**
     * Ends a switch that went no further. Only while the switch still waits
     * on $job, when there is one.
     *
     * @param  array<string, mixed>  $set
     */
    private function end(Import $import, array $set, ?DaemonJob $job = null, ?string $from = null): void
    {
        if ($job !== null && $from !== null) {
            if (! $this->record($import, $job, $from, [...$set, 'switch_job_id' => null])) {
                return;
            }
        } else {
            $import->forceFill($set)->save();
        }
        if (($set['switch_state'] ?? null) === 'failed') {
            $this->released($import);
        }
        // Nothing more switched: apps it joined to Dokploy's network leave it again.
        $this->leave($import, $import->user ?? $import->workspace->owner);
    }

    /** Whether routes of an earlier switch are, or may be, in Traefik still. */
    private function kept(Import $import): bool
    {
        return $import->switched_at !== null || $import->items()->where('routed', true)->exists();
    }

    /**
     * Lets Dokploy's Traefik go once nothing on its machine is switched, when
     * a switch adopted it: adopted, it could be stopped or removed from the
     * panel, which is Dokploy's to do. The imports keep switch_adopted until
     * the machine says it let go (unadopted()), so imports:tidy asks again
     * when the machine couldn't be asked, or the unadopt failed there.
     */
    private function released(Import $import): void
    {
        $machine = $import->machine;
        // Nothing is sent to a machine in another workspace: it's let go once it's back in this one.
        if ($machine === null || ! self::owns($import, $machine)) {
            return;
        }
        $imports = Import::query()->where('machine_id', $machine->id);
        if (! (clone $imports)->where('switch_adopted', true)->exists() || self::liveOn($machine)) {
            return;
        }
        $traefik = self::traefik($machine);
        $user = $import->user ?? $import->workspace->owner;
        if ($traefik === null || $user === null) {
            // Not running, so not reported: imports:tidy lets it go once it is.
            return;
        }
        if (($traefik['details']['managed'] ?? null) !== 'true') {
            // Let go already, or a new container Dokploy started since.
            (clone $imports)->update(['switch_adopted' => false]);

            return;
        }
        $key = (string) $traefik['key'];
        $last = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'unadopt')->where('service', $key)->orderByDesc('created_at')->first();
        // One on its way is waited for. One that failed is asked again, but not every few minutes.
        if ($last !== null && ($last->isActive() ? self::mayRun($last)
            : $last->state !== 'succeeded' && ($last->updated_at?->gt(now()->subMinutes(30)) ?? false))) {
            return;
        }
        try {
            $this->queue->queue($machine, $user, 'unadopt', ['type' => 'unadopt', 'service' => $key], $key);
        } catch (RuntimeException) {
            // The machine can't take it now: imports:tidy asks again.
        }
    }

    /** The machine's word on letting go of Traefik: only once it says so is nothing left to let go. */
    private function unadopted(DaemonJob $job): void
    {
        $machine = $job->machine;
        if ($job->state !== 'succeeded' || $job->service === null || $job->service !== (self::traefik($machine)['key'] ?? null)) {
            return;
        }
        Import::query()->where('machine_id', $machine->id)->where('switch_adopted', true)->update(['switch_adopted' => false]);
    }

    /** Lets go of Traefik where a switch adopted it and the machine hasn't said it let go yet (imports:tidy). */
    public function releaseStuck(): void
    {
        foreach (Import::query()->where('switch_adopted', true)->whereNotNull('machine_id')->with('machine')->get() as $import) {
            $this->released($import);
        }
    }

    /** Whether the machine is still the import's workspace's, as it is now in the database. */
    private static function owns(Import $import, Machine $machine): bool
    {
        $now = Machine::query()->whereKey($machine->id)->value('workspace_id');

        return $now !== null && (int) $now === (int) $import->workspace_id;
    }

    private static function movedAway(Machine $machine): string
    {
        return self::say(':machine isn’t in this workspace any more, so nothing more is sent to it.', ['machine' => $machine->name]);
    }

    /** Whether any import on the machine is switching, or has domains that are, or may be, switched. */
    private static function liveOn(Machine $machine): bool
    {
        return Import::query()->where('machine_id', $machine->id)
            ->where(fn ($q) => $q->whereNotNull('switched_at')->orWhereIn('switch_state', [...self::BUSY, 'switched']))
            ->exists();
    }

    /**
     * Why a job would break domains switched to a moved app, or null: a
     * rollback (its release before the switch isn't on Dokploy's network),
     * a deploy that leaves the network, or whose env names one of Dokploy's
     * services (which it would reach there), or that moves it off the port
     * the routes reach it on, removing it, or removing Dokploy's Traefik.
     * Every job is asked as it's sent to the machine ($id is its record).
     *
     * @param  array<string, mixed>  $job
     */
    public static function refusal(Machine $machine, string $kind, array $job, ?string $id = null): ?string
    {
        if (! in_array($kind, ['deploy', 'rollback', 'service_remove'], true) || ! self::liveOn($machine)) {
            return null;
        }
        $service = (string) ($job['service'] ?? '');
        if ($kind === 'service_remove' && (string) (self::traefik($machine)['key'] ?? '') === $service) {
            return __('Dokploy’s Traefik serves domains switched to ServerOS, so it can’t be removed now. Switch the domains back on the import first.');
        }
        $imports = Import::query()->where('machine_id', $machine->id)
            ->where(fn ($q) => $q->whereNotNull('switched_at')->orWhereIn('switch_state', [...self::BUSY, 'switched']))->get();
        foreach ($imports as $import) {
            // Once the machine's proxy has the ports (handed_at: Traefik stopped, or about to), Traefik's routes reach nothing, so
            // its apps needn't stay on Dokploy's network, nor on releases that are: a hand back puts them back on it first.
            $handedOver = $import->handed_at !== null;
            // Routed, or in routes being written now.
            $items = $import->items()->whereNotNull('service')->where(fn ($q) => $q->where('routed', true)->orWhere('route_state', 'sent'))->get()
                ->filter(fn (ImportItem $item) => $item->routed || in_array($import->switch_state, self::WRITING, true));
            $services = self::services($import->snapshot ?? []);
            foreach ($items as $item) {
                $app = (string) $item->service;
                if ($kind === 'deploy' && $service === $app) {
                    if (! $handedOver && ! self::keepsNetwork($machine, $import, $item, $job, $id)) {
                        return __(':app serves domains switched from Dokploy, so it has to stay on Dokploy’s network. Switch the domains back on the import first.', ['app' => $app]);
                    }
                    // Kept once handed over too: a hand back puts the app back behind Traefik's routes, which still name that port.
                    if (($port = self::portLeft($machine, $import, $item, $job, $id)) !== null) {
                        return __(':app serves domains switched from Dokploy, which Traefik reaches on port :port, and this deploy moves it off that port. Switch the domains back on the import first, then switch them again once it’s deployed.', ['app' => $app, 'port' => (string) $port]);
                    }
                    $reached = isset($services[$item->key]) ? self::reaches($services[$item->key], $job, self::dokployNames($services)) : null;
                    if ($reached !== null) {
                        return __(':app serves domains switched from Dokploy, and :key in its env names :name, which on Dokploy’s network leads to Dokploy’s own service. Change it, or switch the domains back on the import first.', ['app' => $app, 'key' => $reached[0], 'name' => $reached[1]]);
                    }
                }
                if ($kind === 'rollback' && $service === $app && ! $handedOver) {
                    return __(':app serves domains switched from Dokploy, and the release before isn’t on Dokploy’s network, so it can’t roll back now. Switch the domains back on the import first.', ['app' => $app]);
                }
                if ($kind === 'service_remove' && collect(Placement::containers($machine, $app))->contains(fn (array $c) => ($c['key'] ?? null) === $service && ! AppReleases::retired($machine, $c))) {
                    return __(':app serves domains switched from Dokploy, so it can’t be removed now. Switch the domains back on the import first.', ['app' => $app]);
                }
            }
        }

        return null;
    }

    /**
     * Whether a deploy keeps a switched app where Traefik's routes reach it:
     * on Dokploy's network, under the name they use. A Compose app (by its
     * item's key, so even one gone from what was read since) keeps each of
     * its services with a domain there, or, when what was read no longer has
     * it, each that's there under ServerOS's name in what runs now.
     *
     * @param  array<string, mixed>  $job
     */
    private static function keepsNetwork(Machine $machine, Import $import, ImportItem $item, array $job, ?string $id): bool
    {
        if (! str_starts_with($item->key, 'compose:')) {
            return ($job['network'] ?? null) === self::NETWORK;
        }
        $service = self::services($import->snapshot ?? [])[$item->key] ?? null;
        if ($service !== null) {
            $target = app(self::class)->composeTarget($import, $item, $service, $job);

            return is_array($target) && $target['joined'];
        }
        $before = Placement::latestDeploy($machine, (string) $item->service, $id)?->command['job'] ?? null;
        $was = self::composeOf(is_array($before) ? $before : []);
        $now = self::composeOf($job);
        $webs = array_filter(array_keys((array) ($was['services'] ?? [])), fn ($web) => is_string($web) && self::composeJoined($import, $item, $was, $web));

        return $webs === [] ? ($now['networks'][self::NETWORK]['external'] ?? false) === true
            : array_filter($webs, fn (string $web) => ! self::composeJoined($import, $item, $now, $web)) === [];
    }

    /**
     * A deploy's Compose file, read, or null.
     *
     * @param  array<string, mixed>  $spec
     */
    private static function composeOf(array $spec): mixed
    {
        $file = $spec['files']['compose.yaml'] ?? null;
        try {
            return is_string($file) ? Yaml::parse($file) : null;
        } catch (ParseException) {
            return null;
        }
    }

    /** Whether a Compose service is on Dokploy's network, as it is (external), under ServerOS's name for it, which the routes use. */
    private static function composeJoined(Import $import, ImportItem $item, mixed $compose, string $web): bool
    {
        $networks = is_array($compose) ? ($compose['services'][$web]['networks'] ?? null) : null;
        $own = is_array($networks) ? (array_is_list($networks) ? array_fill_keys($networks, null) : $networks) : ['default' => null];

        return in_array(self::composeAlias($import->id, (string) $item->service, $web), (array) ($own[self::NETWORK]['aliases'] ?? []), true)
            && is_array($compose) && ($compose['networks'][self::NETWORK]['external'] ?? false) === true;
    }

    /**
     * The port a switched app's routes reach it on that a deploy moves it
     * off, or null. Traefik's routes go to the port each domain had at the
     * switch (Dokploy's, or else the app's own), and nothing writes them
     * again after a deploy, so a deploy that moves the app off that port
     * would leave the domain answering 502. An app's port is the one it's
     * reached on, so a new one moves it. A Compose service listens on what
     * its program opens, which neither expose (a note) nor ports (what the
     * machine publishes) has to name, and Traefik reaches it over Dokploy's
     * network all the same. So only a port the machine published to the
     * routed one before and publishes to another now says it moved; a list
     * that just doesn't name the routed port goes ahead.
     *
     * @param  array<string, mixed>  $job
     */
    private static function portLeft(Machine $machine, Import $import, ImportItem $item, array $job, ?string $id): ?int
    {
        $service = self::services($import->snapshot ?? [])[$item->key] ?? null;
        if ($service === null) {
            return null;
        }
        // What it runs now, which the routes were checked against, or one since that kept to them.
        $before = Placement::latestDeploy($machine, (string) $item->service, $id)?->command['job'] ?? null;
        $before = is_array($before) ? $before : [];
        foreach (self::enabled($service['domains']) as $domain) {
            if ($service['kind'] !== 'compose') {
                $port = $domain['port'] ?? ($before['port'] ?? null);
                $now = $job['port'] ?? null;
                if (is_int($port) && is_int($now) && $now !== $port && $now !== ($before['port'] ?? null)) {
                    return $port;
                }

                continue;
            }
            $web = $domain['service'];
            $port = $domain['port'];
            if (! is_string($web) || ! is_int($port)) {
                continue;
            }
            $covers = fn (array $m) => $m['from'] <= $port && $port <= $m['to'];
            $now = self::mappings($job, $web);
            if (array_filter($now, $covers) !== []) {
                continue;
            }
            $published = array_filter(array_column($now, 'published'));
            foreach (self::mappings($before, $web) as $was) {
                if ($was['published'] !== null && $covers($was) && in_array($was['published'], $published, true)) {
                    return $port;
                }
            }
        }

        return null;
    }

    /**
     * What a Compose service's expose and ports say of the container's
     * ports, as ranges, each with the machine's side it's published on
     * ("127.0.0.1:8080/tcp"), or null for expose or a port published on
     * whatever the machine picks.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{from: int, to: int, published: string|null}>
     */
    private static function mappings(array $spec, string $web): array
    {
        $file = $spec['files']['compose.yaml'] ?? null;
        try {
            $compose = is_string($file) ? Yaml::parse($file) : null;
        } catch (ParseException) {
            $compose = null;
        }
        $definition = is_array($compose) && is_array($compose['services'] ?? null) ? ($compose['services'][$web] ?? null) : null;
        if (! is_array($definition)) {
            return [];
        }
        $found = [];
        foreach ([...array_map(fn ($e) => [$e, false], (array) ($definition['expose'] ?? [])), ...array_map(fn ($e) => [$e, true], (array) ($definition['ports'] ?? []))] as [$entry, $port]) {
            // 3000, "3000/tcp", "8080:3000", "127.0.0.1:8080:3000-3001/udp", or {target: 3000, published: 8080, host_ip: 127.0.0.1}.
            if (is_array($entry)) {
                $target = is_scalar($entry['target'] ?? null) ? (string) $entry['target'] : '';
                $machine = is_scalar($entry['published'] ?? null) ? (string) $entry['published'] : '';
                $machine = $machine === '' ? '' : (is_string($entry['host_ip'] ?? null) ? "{$entry['host_ip']}:" : '').$machine;
                $protocol = is_string($entry['protocol'] ?? null) ? $entry['protocol'] : 'tcp';
            } else {
                [$mapping, $protocol] = [...explode('/', is_scalar($entry) ? (string) $entry : '', 2), 'tcp'];
                $parts = explode(':', $mapping);
                $target = (string) array_pop($parts);
                $machine = implode(':', $parts);
            }
            if (preg_match('/^(\d+)(?:-(\d+))?$/', trim($target), $m) === 1) {
                $machine = preg_replace('/^0\.0\.0\.0:/', '', trim($machine));
                $found[] = ['from' => (int) $m[1], 'to' => (int) ($m[2] ?? $m[1]), 'published' => $port && $machine !== '' ? strtolower("{$machine}/{$protocol}") : null];
            }
        }

        return $found;
    }

    /**
     * Runs a script in Dokploy's Traefik container.
     *
     * @param  array<string, string>  $env
     */
    private function exec(Import $import, User $user, Machine $machine, string $state, string $command, array $env, int $timeout, ?string $trigger = null): void
    {
        // Run from the machine's word on an earlier step too, which may come after it moved to another workspace.
        if (! self::owns($import, $machine)) {
            throw new RuntimeException(self::movedAway($machine));
        }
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
        ], (string) $traefik['key'], min($timeout, self::TIMEOUT) + 60, trigger: $trigger);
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
     * Dokploy's network, ahead of Dokploy's own routes, a longer path ahead
     * of a shorter one on the same host, with the certificate Dokploy's
     * route has.
     *
     * @param  list<Target>  $targets
     * @param  string  $run  new for each switch, in the routes' names
     */
    public static function routes(Import $import, array $targets, string $run): string
    {
        $routers = [];
        $services = [];
        $n = 0;
        foreach ($targets as $target) {
            foreach ($target['domains'] as $domain) {
                $n++;
                $name = "serveros-import-{$import->id}-{$run}-{$n}";
                $rule = 'Host(`'.$domain['host'].'`)'.($domain['path'] !== '/' ? ' && PathPrefix(`'.$domain['path'].'`)' : '');
                $priority = self::PRIORITY + strlen($domain['path']);
                $services[$name] = ['loadBalancer' => ['servers' => [['url' => "http://{$domain['alias']}:{$domain['port']}"]], 'passHostHeader' => true]];
                if ($domain['https']) {
                    $routers["{$name}-web"] = ['rule' => $rule, 'entryPoints' => ['web'], 'middlewares' => ['redirect-to-https@file'], 'service' => $name, 'priority' => $priority];
                    $routers["{$name}-websecure"] = ['rule' => $rule, 'entryPoints' => ['websecure'], 'service' => $name, 'priority' => $priority, ...($domain['tls'] !== null ? ['tls' => $domain['tls']] : [])];
                } else {
                    $routers["{$name}-web"] = ['rule' => $rule, 'entryPoints' => ['web'], 'service' => $name, 'priority' => $priority];
                }
            }
        }

        return Yaml::dump(['http' => ['routers' => $routers, 'services' => $services]], 8, 2);
    }

    /**
     * One line for each domain, for the scripts: its host, path, scheme, the
     * copy's name on Dokploy's network and port, its routers' name, in the
     * order routes() numbers them, what it answered through Traefik before
     * the switch (- when not known yet), and the names of the copy's own
     * containers on Dokploy's network, as an extended regular expression.
     * Hosts and paths are plain (host()), so none has a space; nor has the
     * expression, from app and service names.
     *
     * @param  list<Target>  $targets
     * @param  array<string, string>  $before  by "host path", as the check said
     */
    private static function probes(Import $import, array $targets, string $run, array $before = []): string
    {
        $lines = [];
        $n = 0;
        foreach ($targets as $target) {
            foreach ($target['domains'] as $domain) {
                $n++;
                $lines[] = implode(' ', [$domain['host'], $domain['path'], $domain['https'] ? 'https' : 'http', $domain['alias'], $domain['port'], "serveros-import-{$import->id}-{$run}-{$n}", $before["{$domain['host']} {$domain['path']}"] ?? '-', $target['own']]);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Shell the scripts share: what one request to an address answers with
     * (its status only: nothing of the answer is kept or shown), plain or
     * over TLS, without following a redirect.
     */
    private const PROBE = <<<'SH'
        api=http://127.0.0.1:8080/api
        end=$(( $(date +%s) + ${LIMIT:-60} ))
        code() { tr -d '\r' | sed -n '1s/^HTTP\/[0-9.]* \([0-9][0-9][0-9]\).*/\1/p'; }
        # A request straight to address $1 port $2, for host $3 and path $4, as Traefik would send it for scheme $5.
        # Sent from inside nc (-e), which reads the answer too: piped in, BusyBox's nc hangs up when the request ends.
        plain() {
          o=$(mktemp)
          PH=$3 PP=$4 PX=$5 PO=$o timeout 8 nc -w 5 "$1" "$2" -e sh -c 'printf "GET %s HTTP/1.1\r\nHost: %s\r\nX-Forwarded-Proto: %s\r\nX-Forwarded-Host: %s\r\nUser-Agent: ServerOS-switch-check\r\nConnection: close\r\n\r\n" "$PP" "$PH" "$PX" "$PH"; head -n 1 > "$PO"' </dev/null >/dev/null 2>&1
          code < "$o"; rm -f "$o"
        }
        # The same through Traefik's port 443, for host $1 and path $2, with the host as the TLS name.
        secure() {
          o=$(mktemp)
          PH=$1 PP=$2 PO=$o timeout 8 nc -w 5 127.0.0.1 443 -e sh -c 'exec 3<&0; printf "GET %s HTTP/1.1\r\nHost: %s\r\nUser-Agent: ServerOS-switch-check\r\nConnection: close\r\n\r\n" "$PP" "$PH" | ssl_client -I -s 3 -n "$PH" 2>/dev/null | head -n 1 > "$PO"' </dev/null >/dev/null 2>&1
          code < "$o"; rm -f "$o"
        }
        # Whether the copy's answer $1 is one to switch to, given what the domain answered through Traefik before ($2):
        # never a server error, and no error at all where it answered without one. DokploySwitch::worse() is the same rule.
        fine() {
          case "$1" in [1-4][0-9][0-9]) ;; *) return 1 ;; esac
          case "$2" in [1-3][0-9][0-9]) case "$1" in [1-3][0-9][0-9]) ;; *) return 1 ;; esac ;; esac
          return 0
        }
        # Whether name $1 leads only to containers on Dokploy's network whose names match $2 (grep -E): another service
        # answering to it too would get some of the domain's requests. 2 when it leads nowhere: the copy isn't there.
        ours() {
          [ -n "$2" ] || return 1
          ips=$(nslookup -type=a "$1." 2>/dev/null </dev/null | sed -n 's/^Address: \([0-9.]*\)$/\1/p')
          [ -n "$ips" ] || return 2
          for ip in $ips; do
            nslookup "$ip" 2>/dev/null </dev/null | sed -n 's/.*name = //p' | head -n 1 | grep -Eq -- "$2" || return 1
          done
        }
        # Says why name $1 isn't one to send domain $2 to, from what ours() returned ($3), and fails; or nothing.
        notours() {
          case "$3" in
            0) return 1 ;;
            2) echo "$1 isn’t on Dokploy’s network, so Traefik can’t reach $2." ;;
            *) echo "Another service on Dokploy’s network answers to $1 too, so $2 could reach it." ;;
          esac
        }
        # What the domain answered before the switch, for a note.
        was() { case "$1" in [0-9][0-9][0-9]) printf ', and %s before the switch' "$1" ;; esac; }
        # The copy's answer, asked again for up to 15 seconds while it has none.
        direct() {
          stop=$(( $(date +%s) + 15 )); c=''
          while [ "$(date +%s)" -lt "$end" ]; do
            c=$(plain "$4" "$5" "$1" "$2" "$3")
            [ -z "$c" ] || break
            [ "$(date +%s)" -lt "$stop" ] && [ "$(date +%s)" -lt "$end" ] || break
            sleep 1
          done
          echo "$c"
        }
        SH;

    /**
     * Reads every route Traefik has and the copies' names on
     * Dokploy's network, asks each copy straight from Traefik's container,
     * and each domain through Traefik as it's served now. Changes nothing.
     */
    public static function checkCommand(): string
    {
        return self::PROBE."\n".<<<'SH'
            if ! wget -q -O /dev/null "$api/version" </dev/null 2>/dev/null; then echo '@api none'; exit 0; fi
            # Every router, not just those whose rule names a host: a path alone or a pattern can take a domain's requests too.
            # A space after each comma keeps it JSON, and keeps the daemon from reading "://host:…@" across fields as a password.
            printf '@routers %s\n' "$(wget -q -O - "$api/http/routers?per_page=10000" </dev/null 2>/dev/null | tr -d '\n' | sed 's/,/, /g')"
            printf '@tcp %s\n' "$(wget -q -O - "$api/tcp/routers?per_page=10000" </dev/null 2>/dev/null | tr -d '\n' | sed 's/,/, /g')"
            for a in $(printf '%s\n' "$PROBES" | awk '{print $4}' | sort -u); do
              ips=$(nslookup -type=a "$a." 2>/dev/null </dev/null | sed -n 's/^Address: \([0-9.]*\)$/\1/p')
              [ -n "$ips" ] || echo "@dns $a none"
              for ip in $ips; do echo "@dns $a $ip $(nslookup "$ip" 2>/dev/null </dev/null | sed -n 's/.*name = //p' | head -n 1)"; done
            done
            while read -r h p s a o r b w; do
              [ -n "$h" ] || continue
              c=$(direct "$h" "$p" "$s" "$a" "$o")
              echo "@direct $a $o $h $p ${c:-none}"
              if [ "$s" = https ]; then t=$(secure "$h" "$p"); else t=$(plain 127.0.0.1 80 "$h" "$p" http); fi
              echo "@before $h $p ${t:-none}"
            done <<EOF
            $PROBES
            EOF
            echo 'Checked Traefik’s routes and each copy.'
            SH;
    }

    /**
     * MODE=switch: asks each copy straight from Traefik's container, writes
     * the routes (keeping the ones from before), waits for Traefik to take
     * them, then asks each domain through Traefik until it answers as its
     * copy does. A copy answering worse than the domain did before the
     * switch (fine()) counts as not answering, and so does one whose name
     * on Dokploy's network leads anywhere but its own containers (ours()),
     * asked before the routes are written and again once they're in. When
     * one doesn't, the routes from before go back. It holds a lock all
     * along, and ends itself before its time is up, so a switch stopped in
     * the panel (which doesn't stop the script in the container) still
     * finishes, and whatever comes next waits for it.
     *
     * MODE=settle: after a switch that stopped without saying how it ended,
     * waits for it to end, and finishes one that never did (the machine
     * restarted, say) by checking its routes as it would have.
     *
     * Either says what's in Traefik in its last lines: "@live new" (these
     * routes), "@live prev" (the ones from before) or "@live none".
     */
    public static function switchCommand(): string
    {
        return self::PROBE."\n".<<<'SH'
            umask 022
            exec 9>"$LOCK"
            flock 9
            # Its time starts once it has the lock: a switch stopped before has ended by then, by itself.
            end=$(( $(date +%s) + ${LIMIT:-60} ))
            # The routes from before are kept in $PREV (empty when there were none) before $PENDING marks a switch
            # partway, and taken away only after the mark: a mark with no $PREV beside it was put back already.
            put_back() {
              if [ -s "$PREV" ]; then mv -f "$PREV" "$FILE"; elif [ -f "$PREV" ]; then rm -f "$FILE"; fi
              rm -f "$FILE.tmp" "$PREV" "$PENDING"
            }
            said() { if [ -f "$FILE" ]; then echo '@live prev'; else echo '@live none'; fi; }
            mine() { [ -f "$FILE" ] && printf '%s\n' "$ROUTES" | cmp -s - "$FILE"; }
            # Waits for Traefik to take each route, then asks each domain through it until it answers as its copy does.
            # It stops at the first that doesn't: the routes go back then, so asking the rest only keeps them in longer.
            verify() {
              waited=$(( $(date +%s) + 20 ))
              for r in $(printf '%s\n' "$PROBES" | awk '{print $6}'); do
                for n in $r-web $(printf '%s\n' "$PROBES" | awk -v r="$r" '$6 == r && $3 == "https" {print r "-websecure"}'); do
                  until wget -q -O - "$api/http/routers/$n@file" </dev/null 2>/dev/null | grep -q '"status":"enabled"'; do
                    if [ "$(date +%s)" -ge "$waited" ] || [ "$(date +%s)" -ge "$end" ]; then echo "Traefik didn’t take ServerOS’s route $n."; return 1; fi
                    sleep 1
                  done
                done
              done
              ok=0; failed=0
              while read -r h p s a o r b w; do
                [ -n "$h" ] || continue
                if [ "$(date +%s)" -ge "$end" ]; then echo "$h$p wasn’t checked in time."; failed=1; break; fi
                # Its name is asked again with the routes in: Traefik sends the domain wherever it leads.
                ours "$a" "$w"; dn=$?
                if notours "$a" "$h$p" "$dn"; then failed=1; break; fi
                stop=$(( $(date +%s) + 15 )); pass=''; t=''; d=''
                while :; do
                  d=$(plain "$a" "$o" "$h" "$p" "$s")
                  if [ "$s" = https ]; then t=$(secure "$h" "$p"); else t=$(plain 127.0.0.1 80 "$h" "$p" http); fi
                  case "$t" in
                    '') ;;
                    "$d") pass=1 ;;
                    [123]??) case "$d" in [123]??) pass=1 ;; esac ;;
                  esac
                  fine "$d" "$b" || pass=''
                  [ -z "$pass" ] || break
                  [ "$(date +%s)" -lt "$stop" ] && [ "$(date +%s)" -lt "$end" ] || break
                  sleep 1
                done
                if [ -n "$pass" ]; then echo "$h$p answers from ServerOS ($t)."; ok=$((ok + 1))
                elif [ -z "$t" ]; then echo "$h$p didn’t answer through Traefik."; failed=1; break
                else echo "$h$p answered ${t} through Traefik, and ${d:-nothing} from ServerOS’s copy$(was "$b")."; failed=1; break; fi
              done <<EOF
            $PROBES
            EOF
              [ $failed = 0 ]
            }
            finish() {
              trap - TERM INT HUP
              rm -f "$PENDING" "$PREV"
              echo '@live new'
              if [ "$ok" = 1 ]; then echo 'Switched 1 domain to ServerOS.'; else echo "Switched $ok domains to ServerOS."; fi
              exit 0
            }
            undo() {
              put_back; said
              if [ -f "$FILE" ]; then echo 'Kept the switch from before: its domains stay on ServerOS, the rest on Dokploy.'; else echo 'Switched back: Dokploy serves every domain again.'; fi
              exit 4
            }

            if [ "$MODE" = settle ]; then
              if [ ! -f "$PENDING" ]; then
                if mine; then echo '@live new'; else said; fi
                echo 'Checked what’s in Traefik.'
                exit 0
              fi
              # A switch that never finished: its routes are checked as it would have, and kept only if they answer.
              trap 'put_back; said; exit 5' TERM INT HUP
              if mine && verify; then finish; fi
              undo
            fi

            # A switch before that never finished leaves routes nobody checked: they go first.
            [ ! -f "$PENDING" ] || put_back
            trap 'said; exit 5' TERM INT HUP
            # Each copy answers straight from here, no worse than the domain did, before anything changes.
            bad=''
            while read -r h p s a o r b w; do
              [ -n "$h" ] || continue
              ours "$a" "$w"; dn=$?
              if notours "$a" "$h$p" "$dn"; then bad=1; continue; fi
              c=$(direct "$h" "$p" "$s" "$a" "$o")
              if [ -z "$c" ]; then echo "$h$p didn’t answer from ServerOS’s copy."; bad=1
              elif ! fine "$c" "$b"; then echo "$h$p answered $c from ServerOS’s copy$(was "$b")."; bad=1; fi
            done <<EOF
            $PROBES
            EOF
            if [ -n "$bad" ]; then said; echo 'Nothing changed: the domains are where they were.'; exit 4; fi

            # The routes from before are kept first, then the mark: stopped in between, nothing is marked, so nothing is put back.
            if [ -f "$FILE" ]; then cp -f "$FILE" "$PREV.tmp"; else : > "$PREV.tmp"; fi && mv -f "$PREV.tmp" "$PREV" \
              || { rm -f "$PREV.tmp"; echo 'ServerOS couldn’t keep the routes from before.'; said; exit 4; }
            : > "$PENDING"
            trap 'put_back; said; exit 5' TERM INT HUP
            if ! printf '%s\n' "$ROUTES" > "$FILE.tmp" || ! mv -f "$FILE.tmp" "$FILE"; then echo 'ServerOS couldn’t write its routes in Traefik’s folder.'; undo; fi
            if verify; then finish; fi
            undo
            SH;
    }

    /**
     * Takes ServerOS's routes out, once a switch still running in Traefik's
     * container has ended, and once Dokploy's app for each domain in them
     * ($BACK, from backProbes()) answers straight from here, as Traefik
     * will send it on: no server error, or no answer, which would leave the
     * domain down once it's Dokploy's again. Unless $ANYWAY, one that
     * doesn't leaves everything as it was ("@dead host path code", exit 3).
     * It fails unless every file is gone: a route file left (a read-only
     * folder, say) keeps its domains on ServerOS, and a mark left would
     * have the next switch put the routes from before back.
     */
    public static function revertCommand(): string
    {
        return self::PROBE."\n".<<<'SH'
            exec 9>"$LOCK"
            flock 9
            # Its time starts once it has the lock, after any switch running has ended.
            end=$(( $(date +%s) + ${LIMIT:-60} ))
            if [ "$ANYWAY" != 1 ]; then
              silent=''
              while read -r h p s a o; do
                [ -n "$h" ] || continue
                c=''
                [ "$a" = - ] || c=$(direct "$h" "$p" "$s" "$a" "$o")
                if [ -z "$c" ] || ! fine "$c" -; then echo "@dead $h $p ${c:-none}"; silent=1; fi
              done <<EOF
            $BACK
            EOF
              if [ -n "$silent" ]; then echo 'Nothing changed: Dokploy doesn’t answer for every domain.'; exit 3; fi
            fi
            rm -f "$FILE" "$FILE.tmp" "$PREV" "$PREV.tmp" "$PENDING"
            for f in "$FILE" "$FILE.tmp" "$PREV" "$PREV.tmp" "$PENDING"; do
              if [ -e "$f" ] || [ -L "$f" ]; then echo "ServerOS couldn’t remove $f, so its routes may still be in Traefik. Switch back again once it can."; exit 1; fi
            done
            echo '@live none'
            echo 'Dokploy serves every domain again.'
            SH;
    }

    /**
     * The route file and the files next to it: the routes from before, kept
     * while new ones are checked (Traefik reads only .yml files), a mark
     * that a switch is partway, and the lock one switch at a time holds.
     *
     * @return array<string, string>
     */
    private static function files(Import $import): array
    {
        $base = self::ROUTES_DIR."/serveros-import-{$import->id}";

        return ['FILE' => "{$base}.yml", 'PREV' => "{$base}.prev", 'PENDING' => "{$base}.pending", 'LOCK' => "/tmp/serveros-import-{$import->id}.lock"];
    }

    /**
     * What a script said is in Traefik: new, prev, none, or null when it
     * never said.
     *
     * @param  list<string>  $output
     */
    private static function liveLine(array $output): ?string
    {
        foreach (array_reverse($output) as $line) {
            if (preg_match('/^@live (new|prev|none|unknown)$/', $line, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * The end of what a script said, for a person: its own lines, without
     * the ones for ServerOS.
     *
     * @param  list<string>  $output
     */
    private static function note(array $output): ?string
    {
        $lines = array_values(array_filter($output, fn (string $line) => ! str_starts_with($line, '@')));

        return implode("\n", array_slice($lines, -20)) ?: null;
    }

    /**
     * A sentence in the reader's language.
     *
     * @param  array<string, string>  $replace
     */
    private static function say(string $key, array $replace = []): string
    {
        $said = __($key, $replace);

        return is_string($said) ? $said : $key;
    }

    /**
     * A domain's host, when it and its path go into Traefik's rule and the
     * scripts as they are: plain names and paths only, so none can reach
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
     * writes then, and its routes are, or may be, in Traefik.
     */
    public static function live(Import $import): bool
    {
        return in_array($import->switch_state, [...self::BUSY, 'switched'], true) || $import->switched_at !== null
            || in_array($import->handoff_state, [...DokployHandoff::BUSY, 'handed'], true) || $import->handed_at !== null;
    }

    private function machine(Import $import): Machine
    {
        $machine = $import->machine;
        if ($machine === null) {
            throw new RuntimeException(__('Choose the machine to move it to first.'));
        }
        DokployMove::assertOwnMachine($import, $machine);
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            throw new RuntimeException($reason);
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
