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
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\SiteSwitches;
use App\Support\Projects\Placement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Hands ports 80 and 443 from Dokploy's Traefik to ServerOS's own proxy, once
 * the domains are switched (DokploySwitch) and every domain Traefik serves
 * belongs to a moved app.
 *
 * First Traefik is asked, through its API, for every domain it routes: one
 * that no moved app has stops the handoff before anything changes. Then a
 * one-off container sets Traefik not to restart and stops it, and each moved
 * app is deployed again with its domains, which puts them on the machine's
 * proxy (Caddy by default). That proxy gets its own certificates. An app
 * behind basic auth in Dokploy gets the same login, set while it's on a
 * placeholder domain, so it's never served without it.
 *
 * If an app doesn't take its domains, everything goes back: another one-off
 * container stops ServerOS's proxy and starts Traefik, restarting with the
 * machine again. Handing back does the same.
 *
 * @phpstan-import-type Service from DokploySnapshot
 *
 * @phpstan-type Target array{item: ImportItem, name: string, appName: string, domains: list<string>, https: bool, auth: array{user: string, password: string}|null, deploy: array<string, mixed>}
 */
final class DokployHandoff
{
    /** Partway through handing the ports over, or back. */
    public const BUSY = ['checking', 'freeing', 'routing', 'restoring'];

    /** The one-off containers' service names start with it. */
    public const HELPER_PREFIX = 'dokploy-handoff-';

    /** Dokploy's Traefik container. */
    public const TRAEFIK = 'dokploy-traefik';

    /** What runs the one-off steps: the Docker CLI, with the machine's Docker socket. */
    private const HELPER_IMAGE = 'docker:27-cli';

    /** Each proxy ServerOS runs, by its systemd unit. */
    private const UNITS = ['caddy' => 'caddy', 'nginx' => 'nginx', 'apache' => 'apache2', 'traefik' => 'traefik'];

    /** Where an app behind basic auth waits while its login is set, served over plain HTTP. */
    private const PLACEHOLDER = 'serveros-handoff.invalid';

    /** The longest the panel waits on a step before it counts as stuck. */
    private const TIMEOUT = 1800;

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * What handing over would do: each moved app with its domains, and
     * anything that has to be sorted out first.
     *
     * @return array{targets: list<Target>, problems: list<string>}
     */
    public function plan(Import $import, Machine $machine): array
    {
        $problems = [];
        $proxy = $machine->proxy ?? 'caddy';
        if (! isset(self::UNITS[$proxy])) {
            $problems[] = self::t(':machine is set to use no reverse proxy. Choose one for it first, and that one takes the ports.', ['machine' => $machine->name]);
        }
        $items = $import->items()->get()->keyBy('key');
        $targets = [];
        // Host ports given to Compose apps in this plan, so two don't get the same one.
        $reserved = [];
        foreach (self::services($import->snapshot ?? []) as $key => $service) {
            if ($service['domains'] === [] || ! in_array($service['kind'], ['application', 'compose'], true)) {
                continue;
            }
            $item = $items[$key] ?? null;
            if ($item === null || $item->state !== ImportItem::DONE || $item->service === null) {
                $problems[] = self::t(':name hasn’t moved, and its domains would go offline with Dokploy’s Traefik. Move it first.', ['name' => $service['name']]);

                continue;
            }
            $target = $this->target($import, $machine, $item, $service, $problems, $reserved);
            if ($target !== null) {
                $targets[] = $target;
            }
        }
        if ($targets === [] && $problems === []) {
            $problems[] = self::t('No moved app has a domain, so there’s nothing for ServerOS’s proxy to serve.');
        }

        return ['targets' => $targets, 'problems' => $problems];
    }

    /**
     * @param  Service  $service
     * @param  list<string>  $problems
     * @param  list<int>  $reserved
     * @return Target|null
     */
    private function target(Import $import, Machine $machine, ImportItem $item, array $service, array &$problems, array &$reserved): ?array
    {
        $name = $service['name'];
        $deploy = Placement::latestDeploy($machine, (string) $item->service);
        $spec = is_array($deploy?->command['job'] ?? null) ? $deploy->command['job'] : null;
        if ($spec === null) {
            $problems[] = self::t(':name has no deploy on :machine to give its domains to. Move it again.', ['name' => $name, 'machine' => $machine->name]);

            return null;
        }
        $hosts = [];
        $ports = [];
        $https = false;
        $web = null;
        foreach ($service['domains'] as $domain) {
            $host = DokploySwitch::host($domain);
            if ($host === null) {
                $problems[] = self::t(':domain on :name isn’t a plain domain ServerOS’s proxy can serve.', ['domain' => $domain['host'], 'name' => $name]);

                continue;
            }
            if ($domain['path'] !== '/') {
                $problems[] = self::t(':domain:path on :name: ServerOS’s proxy serves whole domains, not paths. Give it a domain of its own in Dokploy and read it again.', ['domain' => $host, 'path' => $domain['path'], 'name' => $name]);

                continue;
            }
            $hosts[] = $host;
            $https = $https || $domain['https'];
            $ports[] = $domain['port'] ?? ($spec['port'] ?? null);
            $web ??= $domain['service'];
            if ($service['kind'] === 'compose' && $domain['service'] !== $web) {
                $problems[] = self::t(':name has domains on more than one of its services. ServerOS’s proxy sends an app’s domains to one of them.', ['name' => $name]);

                return null;
            }
        }
        $ports = array_values(array_unique($ports, SORT_REGULAR));
        if ($hosts === []) {
            return null;
        }
        if (count($ports) !== 1 || ! is_int($ports[0])) {
            $problems[] = self::t(':name’s domains go to more than one port. ServerOS’s proxy sends an app’s domains to one.', ['name' => $name]);

            return null;
        }
        $auth = null;
        if ($service['security'] > 0) {
            // Read before logins were kept: none.
            $logins = $service['auth'] ?? [];
            if ($logins === []) {
                $problems[] = $import->source === 'api'
                    ? self::t(':name is behind basic auth in Dokploy, and its login wasn’t read yet. Read the import again first.', ['name' => $name])
                    : self::t(':name is behind basic auth in Dokploy, and its login wasn’t read yet. Import the project’s file again first.', ['name' => $name]);

                return null;
            }
            if (count($logins) > 1) {
                $problems[] = self::t(':name has :count basic auth logins in Dokploy, and ServerOS’s proxy takes one. Keep one in Dokploy and read it again.', ['name' => $name, 'count' => (string) count($logins)]);

                return null;
            }
            $auth = $logins[0];
        }

        $hosts = array_values(array_unique($hosts));
        $job = [...$spec, 'domains' => $hosts, 'https' => $https];
        if ($service['kind'] === 'compose') {
            $job = $this->published($machine, $job, (string) $web, $ports[0], $name, $problems, $reserved);
            if ($job === null) {
                return null;
            }
        } elseif (($spec['port'] ?? null) !== $ports[0]) {
            $job['port'] = $ports[0];
        }

        return ['item' => $item, 'name' => $name, 'appName' => $service['appName'], 'domains' => $hosts, 'https' => $https, 'auth' => $auth, 'deploy' => $job];
    }

    /**
     * A Compose app's proxy reaches its web service on a port it publishes on
     * the machine (only to the machine itself), so that's added.
     *
     * @param  array<string, mixed>  $job
     * @param  list<string>  $problems
     * @param  list<int>  $reserved
     * @return array<string, mixed>|null
     */
    private function published(Machine $machine, array $job, string $web, int $port, string $name, array &$problems, array &$reserved): ?array
    {
        try {
            $compose = Yaml::parse((string) ($job['files']['compose.yaml'] ?? ''));
        } catch (ParseException) {
            $compose = null;
        }
        if (! is_array($compose) || ! is_array($compose['services'][$web] ?? null)) {
            $problems[] = self::t(':name’s Compose file has no :service service to send its domains to.', ['name' => $name, 'service' => $web]);

            return null;
        }
        // A port it has already stays its own; a new one isn't one another app in this plan has.
        $host = is_int($job['port'] ?? null) && $job['port'] > 0 && ! in_array($job['port'], $reserved, true) ? $job['port'] : Placement::freePort($machine, 20000);
        while (in_array($host, $reserved, true)) {
            $host = Placement::freePort($machine, $host + 1);
        }
        $reserved[] = $host;
        $mapping = "127.0.0.1:{$host}:{$port}";
        $ports = (array) ($compose['services'][$web]['ports'] ?? []);
        if (! in_array($mapping, $ports, true)) {
            $compose['services'][$web]['ports'] = [...$ports, $mapping];
        }
        $file = Yaml::dump($compose, 8, 2, Yaml::DUMP_NULL_AS_TILDE);

        return [...$job, 'port' => $host, 'files' => ['compose.yaml' => $file], 'commit' => sha1("dokploy-compose\n".$file)];
    }

    /**
     * Starts handing the ports over: Traefik is asked what it serves first.
     *
     * @return list<string> the domains ServerOS's proxy will serve
     */
    public function start(Import $import, User $user): array
    {
        $machine = $this->machine($import);
        $stale = $this->stale($import);
        if (in_array($import->handoff_state, self::BUSY, true) && ! $stale) {
            throw new RuntimeException(__('It’s handing the ports over already. Wait for it to finish.'));
        }
        if ($import->handoff_state === 'handed') {
            throw new RuntimeException(__('ServerOS’s proxy has the ports already.'));
        }
        // Apps behind basic auth don't switch (they'd be served without it), so an import of only those goes straight to the handoff.
        $switchable = app(DokploySwitch::class)->targets($import, $machine) !== [];
        if ($switchable && $import->switch_state !== 'switched') {
            throw new RuntimeException(__('Switch the domains first, so each one has answered from ServerOS before Dokploy’s Traefik stops.'));
        }
        if (in_array($import->switch_state, DokploySwitch::BUSY, true)) {
            throw new RuntimeException(__('It’s switching the domains. Wait for it to finish.'));
        }
        if (DokploySwitch::traefik($machine) === null) {
            throw new RuntimeException(__('Dokploy’s Traefik isn’t running on :machine, so there’s nothing to hand over.', ['machine' => $machine->name]));
        }
        $plan = $this->plan($import, $machine);
        foreach ($plan['targets'] as $target) {
            // A deploy of its own, finishing after the handoff's, would put the app back without its domains.
            // Held ones too (a push waiting its turn): their spec was taken before the handoff's.
            $held = DaemonJob::query()->where('machine_id', $machine->id)->where('service', (string) $target['item']->service)
                ->where('kind', 'deploy')->where('held', true)->whereIn('state', ['queued', 'running'])->exists();
            if ($held || AppDeploys::busy($machine, (string) $target['item']->service) !== null) {
                $plan['problems'][] = self::t(':name is deploying. Wait for it to finish, then hand the ports over.', ['name' => $target['name']]);
            }
        }
        if ($plan['problems'] !== []) {
            throw new RuntimeException(implode("\n", $plan['problems']));
        }
        // Only while the domains stay as they were checked: a switch back starting at the same moment wins or loses as a whole.
        $switched = fn ($q) => $switchable ? $q->where('switch_state', 'switched') : $q->where(fn ($q) => $q->whereNull('switch_state')->orWhereNotIn('switch_state', DokploySwitch::BUSY));
        if (! $this->claim($import, ['failed', 'restored'], 'checking', $stale, none: true, also: $switched)) {
            throw new RuntimeException(__('It’s handing the ports over already, or the domains are switching. Wait for it to finish.'));
        }
        $import->items()->update(['handoff_state' => null, 'handoff_job_id' => null, 'handoff_note' => null]);
        try {
            $this->ask($import, $user, $machine);
        } catch (RuntimeException $e) {
            $this->record($import, null, 'checking', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);

            throw $e;
        }

        return array_merge(...array_map(fn (array $t) => $t['domains'], $plan['targets']));
    }

    /** Hands the ports back to Dokploy's Traefik. */
    /** @return 'cancelled'|'restoring' whether it only stopped a check that hadn't changed anything, or is giving the ports back */
    public function back(Import $import, User $user): string
    {
        $stale = $this->stale($import);
        $from = ['handed', 'failed'];
        if ((! in_array($import->handoff_state, $from, true) && ! $stale) || ($import->handoff_state === 'failed' && $import->handed_at === null && ! $stale)) {
            throw new RuntimeException(__('ServerOS’s proxy doesn’t have the ports, so there’s nothing to hand back.'));
        }
        // Stuck while asking Traefik, before anything changed: there's nothing to give back, so nothing runs on the machine.
        if ($stale && $import->handoff_state === 'checking' && $import->handed_at === null) {
            if (! $this->claim($import, [], 'restored', true, set: ['handoff_note' => self::t('Stopped before anything changed: Dokploy’s Traefik kept the ports.')])) {
                throw new RuntimeException(__('It’s handing the ports over already. Wait for it to finish.'));
            }

            return 'cancelled';
        }
        // Everything after this runs on the machine: refused before the claim, so it stays as it was to try again.
        $this->machine($import);
        if (! $this->claim($import, $from, 'restoring', $stale)) {
            throw new RuntimeException(__('It’s handing the ports over already. Wait for it to finish.'));
        }
        // Kept as failed, to try again; said here too, since nothing was sent.
        $error = $this->restore($import, $user, null);
        if ($error !== null) {
            throw new RuntimeException($error);
        }

        return 'restoring';
    }

    /** One of the handoff's jobs finished. */
    public function jobFinished(DaemonJob $job): void
    {
        if (in_array($job->kind, ['deploy', 'site_options'], true)) {
            $item = ImportItem::query()->where('handoff_job_id', $job->id)->whereIn('handoff_state', ['guarding', 'locking', 'routing'])->with('import')->first();
            if ($item !== null) {
                $this->itemFinished($item, $job);

                return;
            }
        }
        if (! in_array($job->kind, ['service_exec', 'deploy', 'adopt'], true)) {
            return;
        }
        $import = Import::query()->where('handoff_job_id', $job->id)->first();
        if ($import === null) {
            return;
        }
        $user = $job->user ?? $import->user;
        $ok = $job->state === 'succeeded' && ($job->kind !== 'service_exec' || (int) ($job->result['exit_code'] ?? -1) === 0);
        $why = self::why($job);

        if ($import->handoff_state === 'checking' && $job->kind === 'adopt') {
            // Traefik is ServerOS's to run commands in now (changing nothing about it): ask it.
            if (! $ok || $user === null) {
                $this->record($import, $job, 'checking', ['handoff_state' => 'failed', 'handoff_note' => self::t('ServerOS couldn’t take over Dokploy’s Traefik to ask it: :why', ['why' => $why])]);
            } elseif ($this->record($import, $job, 'checking', ['handoff_job_id' => null])) {
                try {
                    $this->exec($import, $user, $this->machine($import), 'checking', self::routersCommand(), 60);
                } catch (RuntimeException $e) {
                    $this->record($import, null, 'checking', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);
                }
            }

            return;
        }

        if ($import->handoff_state === 'checking' && $job->kind === 'service_exec') {
            $others = $ok ? $this->unknownDomains($import, implode("\n", ServiceView::output($job))) : null;
            if ($others === null || $others !== [] || $user === null) {
                $note = match (true) {
                    $others === null => __('Couldn’t ask Dokploy’s Traefik which domains it serves: :why', ['why' => $why]),
                    $others !== [] => __('Dokploy’s Traefik also serves :domains, which no moved app has, so nothing changed. Move them first.', ['domains' => implode(', ', $others)]),
                    default => __('Nobody to run it as.'),
                };
                $this->record($import, $job, 'checking', ['handoff_state' => 'failed', 'handoff_note' => $note]);

                return;
            }
            // Recorded before the stop is sent: from the moment it may run, Traefik may be stopped, however the panel fares.
            $attempt = self::attempt();
            if ($this->record($import, $job, 'checking', ['handoff_state' => 'freeing', 'handoff_job_id' => null, 'handed_at' => now(), 'handoff_attempt' => $attempt])) {
                $this->free($import, $user, self::fingerprint(implode("\n", ServiceView::output($job))), $attempt);
            }

            return;
        }

        if ($import->handoff_state === 'freeing' && $job->kind === 'deploy') {
            if (! $ok || $user === null) {
                // It may have stopped Traefik before it failed: start it again.
                if ($this->record($import, $job, 'freeing', ['handoff_state' => 'restoring', 'handoff_job_id' => null, 'handed_at' => $import->handed_at ?? now()])) {
                    $this->restore($import, $user ?? $import->user, __('Couldn’t stop Dokploy’s Traefik: :why', ['why' => $why]));
                }

                return;
            }
            // From here Traefik is stopped, so the ports count as handed over until it has them back, however this ends.
            if ($this->record($import, $job, 'freeing', ['handoff_state' => 'routing', 'handoff_job_id' => null, 'handed_at' => now()])) {
                $this->route($import, $user);
            }

            return;
        }

        if ($import->handoff_state === 'restoring' && $job->kind === 'deploy') {
            $note = $import->handoff_note;
            // Once, with its cleanup: a second word of the same job finds it done and changes nothing.
            $recorded = DB::transaction(function () use ($import, $job, $ok, $note, $why) {
                $recorded = $this->record($import, $job, 'restoring', $ok
                    ? ['handoff_state' => 'restored', 'handed_at' => null, 'handoff_note' => $note ?? __('Dokploy’s Traefik has ports 80 and 443 again.')]
                    : ['handoff_state' => 'failed', 'handoff_note' => trim(($note === null ? '' : $note."\n").__('Couldn’t give the ports back to Dokploy’s Traefik: :why', ['why' => $why]))]);
                if ($recorded && $ok) {
                    $import->items()->update(['handoff_state' => null, 'handoff_job_id' => null]);
                }

                return $recorded;
            });
            if ($recorded) {
                Activity::system($import->workspace_id, $ok ? 'import.handed_back' : 'import.handoff_failed', $import->label, $import->machine);
            }
        }
    }

    /**
     * Sets Traefik not to restart, and stops it.
     *
     * @param  string  $attempt  what the move to freeing wrote, so this request knows the handoff is still its own
     */
    private function free(Import $import, User $user, string $checked, string $attempt): void
    {
        // Still this request's: one stalled past the point a hand back may take it over sends nothing. The attempt, not the
        // row's updated_at, says so: other writes to the import (a move recording moved_at, say) don't make it someone else's.
        $ours = fn () => Import::query()->whereKey($import->id)->where('handoff_state', 'freeing')->whereNull('handoff_job_id')->where('handoff_attempt', $attempt);
        if (! $ours()->exists()) {
            return;
        }
        try {
            // Run when Traefik's answer comes, so the machine may have gone, or left the workspace, since the handoff began.
            $machine = $this->machine($import);
            $job = $this->runHelper($machine, $user, $this->helper($import, implode(' && ', [
                // Only on the routes that were checked: one Traefik loaded since (a new app's) would go down with it unchecked.
                '[ "$(docker exec '.self::TRAEFIK.' sh -c \''.self::routesCommand().'\' | tr -d \' \t\r\n\' | sha256sum | cut -c1-64)" = "'.$checked.'" ] || { echo "Dokploy’s Traefik has routes it didn’t have when they were checked, so it wasn’t stopped. Hand over the ports again to check them again."; exit 3; }',
                'docker update --restart=no '.self::TRAEFIK,
                'docker stop -t 10 '.self::TRAEFIK,
            ])));
        } catch (RuntimeException $e) {
            // The gateway may have taken it before its answer was lost, so Traefik may stop yet: it stays counted as handed over,
            // and Hand back (harmless if it didn't stop) puts it back.
            $this->record($import, null, 'freeing', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);

            return;
        }
        if ($ours()->update(['handoff_job_id' => $job->id, 'updated_at' => now()]) === 1) {
            $import->refresh();
            $this->settle($job);

            return;
        }
        // Taken over while it was being sent: the stop goes out with nothing following it, so it's undone.
        $import->refresh();
        // A restore that's on its way already may run before it: this one, sent after the stop, runs after it, and becomes the one followed.
        if (in_array($import->handoff_state, ['restored', 'failed', 'restoring'], true)
            && Import::query()->whereKey($import->id)->whereIn('handoff_state', ['restored', 'failed', 'restoring'])->update(['handoff_state' => 'restoring', 'handoff_job_id' => null, 'handed_at' => $import->handed_at ?? now(), 'updated_at' => now()]) === 1) {
            $this->restore($import->refresh(), $user, self::t('A stop of Dokploy’s Traefik went out after the handoff was taken over, so it’s been started again.'));
        }
    }

    /**
     * Gives every moved app its domains on ServerOS's proxy: one first, which
     * installs and starts the proxy, then the rest together (two deploys
     * installing it at once trip over each other).
     */
    private function route(Import $import, User $user): void
    {
        // Run when the stop finishes, so the machine may have gone, or left the workspace, since the handoff began. Traefik
        // is stopped by now: it ends failed with Hand back open, rather than going back on its own to a machine that can't take it.
        try {
            $machine = $this->machine($import);
        } catch (RuntimeException $e) {
            $this->record($import, null, 'routing', ['handoff_state' => 'failed', 'handoff_note' => $e->getMessage()]);

            return;
        }
        $plan = $this->plan($import, $machine);
        // Something changed since it was checked (an app redeployed differently, say): Traefik gets the ports back.
        if ($plan['problems'] !== []) {
            if ($this->record($import, null, 'routing', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
                $this->restore($import, $user, implode("\n", $plan['problems']));
            }

            return;
        }
        // One without a login first: the simplest way to get the proxy going.
        $targets = collect($plan['targets'])->sortBy(fn (array $t) => $t['auth'] === null ? 0 : 1)->values();
        $first = $targets->shift();
        if ($first === null) {
            $this->settleRouting($import, $user);

            return;
        }
        ImportItem::query()->whereKey($targets->map(fn (array $t) => $t['item']->id)->push($first['item']->id)->all())->update(['handoff_state' => 'waiting', 'handoff_job_id' => null, 'handoff_note' => null]);
        $job = $this->send($machine, $user, $first);
        if ($job !== null) {
            $this->settle($job);
        }
        $this->settleRouting($import->fresh() ?? $import, $user);
    }

    /** Once the proxy is up (an app took a domain on it), the apps waiting for it go together. */
    private function release(Import $import, User $user): void
    {
        if ($import->handoff_state !== 'routing' || ! $import->items()->whereIn('handoff_state', ['locking', 'routed'])->exists()) {
            return;
        }
        try {
            $machine = $this->machine($import);
        } catch (RuntimeException $e) {
            // Not sent: each says why, and the handoff settles as the rest finish.
            $import->items()->where('handoff_state', 'waiting')->update(['handoff_state' => 'failed', 'handoff_note' => mb_substr($e->getMessage(), 0, 1000)]);

            return;
        }
        $waiting = $import->items()->where('handoff_state', 'waiting')->pluck('id')->all();
        $jobs = [];
        foreach ($this->plan($import, $machine)['targets'] as $target) {
            if (in_array($target['item']->id, $waiting, true) && ($job = $this->send($machine, $user, $target)) !== null) {
                $jobs[] = $job;
            }
        }
        foreach ($jobs as $job) {
            $this->settle($job);
        }
    }

    /**
     * Deploys an app with its domains, or first on a placeholder over plain
     * HTTP when it's behind basic auth, so its login is in place before its
     * domains are. Null when it couldn't be sent (the item says why), or
     * when another request is sending it.
     *
     * @param  Target  $target
     */
    private function send(Machine $machine, User $user, array $target): ?DaemonJob
    {
        $item = $target['item'];
        // Taken off the waiting list first: two apps finishing at once both release the rest, and each is sent once.
        if (ImportItem::query()->whereKey($item->id)->where('handoff_state', 'waiting')->update(['handoff_state' => 'sending', 'handoff_job_id' => null]) !== 1) {
            return null;
        }
        $sending = fn () => ImportItem::query()->whereKey($item->id)->where('handoff_state', 'sending');
        try {
            if ($target['auth'] !== null) {
                $job = $this->queue->deploy($machine, $user, [...$target['deploy'], 'domains' => [$this->placeholder($item)], 'https' => false]);
                $state = 'guarding';
            } else {
                $job = $this->queue->deploy($machine, $user, $target['deploy']);
                $state = 'routing';
            }

            return $sending()->update(['handoff_state' => $state, 'handoff_job_id' => $job->id, 'handoff_note' => null]) === 1 ? $job : null;
        } catch (RuntimeException $e) {
            $sending()->update(['handoff_state' => 'failed', 'handoff_job_id' => null, 'handoff_note' => mb_substr($e->getMessage(), 0, 1000)]);

            return null;
        }
    }

    private function itemFinished(ImportItem $item, DaemonJob $job): void
    {
        $import = $item->import;
        $user = $job->user ?? $import->user;
        $ok = $job->state === 'succeeded';
        $state = (string) $item->handoff_state;
        $machine = $import->machine;
        $target = $machine === null ? null : collect($this->plan($import, $machine)['targets'])->first(fn (array $t) => $t['item']->id === $item->id);
        $fail = fn (string $why) => ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', $state)
            ->update(['handoff_state' => 'failed', 'handoff_note' => mb_substr($why, 0, 1000)]);

        // A deploy counts only once the proxy took it: otherwise it says why it left the proxy alone.
        $note = is_string($job->result['proxy_note'] ?? null) && $job->result['proxy_note'] !== '' ? $job->result['proxy_note'] : null;
        if (! $ok || $user === null || $machine === null || $target === null) {
            $fail(self::why($job));
        } elseif ($note !== null && $state !== 'locking') {
            $fail($note);
        } elseif ($state === 'guarding') {
            // The login goes in while only the placeholder reaches the app.
            $stored = [...SiteSwitches::stored($machine, (string) $item->service), 'user' => $target['auth']['user'] ?? 'admin', 'hash' => password_hash((string) ($target['auth']['password'] ?? ''), PASSWORD_BCRYPT)];
            try {
                $this->machine($import);
                $next = $this->queue->queue($machine, $user, SiteSwitches::KIND, SiteSwitches::job((string) $item->service, $stored), (string) $item->service, 120);
                // Read again under a lock: another app's login, written while this one was being sent, stays.
                DB::transaction(function () use ($machine, $item, $stored, $next) {
                    $locked = Machine::query()->whereKey($machine->id)->lockForUpdate()->firstOrFail();
                    $settings = $locked->app_settings ?? [];
                    $settings[(string) $item->service] = [...($settings[(string) $item->service] ?? []), 'site' => $stored, 'site_job' => $next->id];
                    $locked->forceFill(['app_settings' => $settings])->save();
                });
                $machine->refresh();
                $this->advance($item, $job, $state, 'locking', $next);
            } catch (RuntimeException $e) {
                $fail($e->getMessage());
            }
        } elseif ($state === 'locking') {
            try {
                $this->machine($import);
                $this->advance($item, $job, $state, 'routing', $this->queue->deploy($machine, $user, $target['deploy']));
            } catch (RuntimeException $e) {
                $fail($e->getMessage());
            }
        } else {
            ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', $state)->update(['handoff_state' => 'routed', 'handoff_note' => null]);
        }

        if ($user !== null) {
            $this->release($import->fresh() ?? $import, $user);
            $this->settleRouting($import->fresh() ?? $import, $user);
        }
    }

    /** Moves an item on to its next job, only while it still waits on the last one. */
    private function advance(ImportItem $item, DaemonJob $job, string $from, string $to, DaemonJob $next): void
    {
        $moved = ImportItem::query()->whereKey($item->id)->where('handoff_job_id', $job->id)->where('handoff_state', $from)
            ->update(['handoff_state' => $to, 'handoff_job_id' => $next->id]);
        if ($moved === 1) {
            $this->settle($next);
        }
    }

    /**
     * Once no app is on its way: handed over when they all took their
     * domains, or everything goes back to Dokploy's Traefik.
     */
    private function settleRouting(Import $import, User $user): void
    {
        if ($import->handoff_state !== 'routing' || $import->items()->whereIn('handoff_state', ['sending', 'guarding', 'locking', 'routing'])->exists()) {
            return;
        }
        // The first app didn't get the proxy going, so the rest weren't tried.
        $import->items()->where('handoff_state', 'waiting')->update(['handoff_state' => 'failed', 'handoff_note' => self::t('Not tried: the app before it didn’t get ServerOS’s proxy going.')]);
        $machine = $import->machine;
        $plan = $machine === null ? ['targets' => [], 'problems' => []] : $this->plan($import, $machine);
        $targets = collect($plan['targets'])->keyBy(fn (array $t) => $t['item']->id);
        foreach ($import->items()->where('handoff_state', 'routed')->get() as $item) {
            // Changed meanwhile (a deploy outside the handoff), so it may not serve what it took.
            if (! $targets->has($item->id)) {
                ImportItem::query()->whereKey($item->id)->where('handoff_state', 'routed')
                    ->update(['handoff_state' => 'failed', 'handoff_note' => mb_substr(implode("\n", $plan['problems']) ?: self::t(':name changed while the ports were handed over.', ['name' => (string) $item->service]), 0, 1000)]);

                continue;
            }
            // A deploy started meanwhile, outside the handoff, and finishing after it, decides what the app serves.
            $latest = $machine === null ? null : Placement::latestDeploy($machine, (string) $item->service);
            $domains = (array) ($latest?->command['job']['domains'] ?? []);
            $wanted = $targets[$item->id]['domains'];
            if ($latest !== null && $latest->id !== $item->handoff_job_id && array_diff($wanted, $domains) !== []) {
                ImportItem::query()->whereKey($item->id)->where('handoff_state', 'routed')
                    ->update(['handoff_state' => 'failed', 'handoff_note' => self::t('Another deploy of :name came after the handoff’s, without its domains.', ['name' => (string) $item->service])]);
            }
        }
        $failed = $import->items()->where('handoff_state', 'failed')->get();
        // Something changed since it was checked, so it may not serve everything it should: back to Traefik.
        if ($failed->isEmpty() && $plan['problems'] !== []) {
            if ($this->record($import, null, 'routing', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
                $this->restore($import, $user, implode("\n", $plan['problems']));
            }

            return;
        }
        if ($failed->isEmpty()) {
            if ($this->record($import, null, 'routing', ['handoff_state' => 'handed', 'handed_at' => now(), 'handoff_note' => __('ServerOS’s proxy has ports 80 and 443, and serves every domain.')])) {
                Activity::system($import->workspace_id, 'import.handed', $import->label, $import->machine);
            }

            return;
        }
        $why = $failed->map(fn (ImportItem $item) => "{$item->service}: {$item->handoff_note}")->implode("\n");
        if ($this->record($import, null, 'routing', ['handoff_state' => 'restoring', 'handoff_job_id' => null])) {
            $this->restore($import, $user, __("These apps didn’t take their domains, so Dokploy’s Traefik has the ports again:\n:apps", ['apps' => $why]));
        }
    }

    /**
     * Stops ServerOS's proxy and starts Traefik again, restarting with the
     * machine as before. Returns why it couldn't be sent, if it couldn't.
     */
    private function restore(Import $import, ?User $user, ?string $why): ?string
    {
        try {
            // Found here, so a machine that can't take it (gone, or its daemon too old) ends failed, with Hand back still open.
            $machine = $this->machine($import);
            $unit = self::UNITS[$machine->proxy ?? 'caddy'] ?? 'caddy';
            if ($user === null) {
                throw new RuntimeException(__('Nobody to run it as.'));
            }
            $job = $this->runHelper($machine, $user, $this->helper($import, self::restoreCommand($unit), host: true));
        } catch (RuntimeException $e) {
            $this->waiting($import)->update(['handoff_state' => 'failed', 'handoff_note' => trim(($why ?? '')."\n".$e->getMessage()), 'updated_at' => now()]);
            $import->refresh();

            return $e->getMessage();
        }
        // Linked only while the import waits for a restore: one whose answer came late doesn't take over a newer one's place.
        if ($this->waiting($import)->update(['handoff_job_id' => $job->id, 'handoff_note' => $why, 'updated_at' => now()]) === 1) {
            $import->refresh();
            $this->settle($job);
        } else {
            $import->refresh();
        }

        return null;
    }

    /**
     * Gives the ports back to Traefik, or leaves them with the machine's proxy
     * when Traefik can't take them: it's gone, or doesn't stay up. Either way
     * something serves the domains. The proxy is a service of the machine's
     * own, reached from the container through the machine's first process.
     */
    public static function restoreCommand(string $unit): string
    {
        $host = 'nsenter -t 1 -m -u -i -n -p systemctl';
        $traefik = self::TRAEFIK;

        return implode("\n", [
            "docker inspect {$traefik} >/dev/null 2>&1 || { echo ".escapeshellarg(self::t('Dokploy’s Traefik container is gone, so ServerOS’s proxy keeps the ports.')).'; exit 1; }',
            "{$host} disable --now {$unit} 2>/dev/null || true",
            "if docker update --restart=always {$traefik} && docker start {$traefik} && sleep 5 && [ \"$(docker inspect -f '{{.State.Running}}' {$traefik})\" = true ]; then exit 0; fi",
            // Down, or starting and stopping: kept from coming back on its own while the proxy serves.
            "docker update --restart=no {$traefik}; docker stop -t 10 {$traefik}",
            "{$host} enable --now {$unit}",
            'echo '.escapeshellarg(self::t('Dokploy’s Traefik didn’t start, so ServerOS’s proxy has the ports again.')),
            'exit 1',
        ]);
    }

    /** @return Builder<Import> the import, while it's restoring with no restore linked yet */
    private function waiting(Import $import): Builder
    {
        return Import::query()->whereKey($import->id)->where('handoff_state', 'restoring')->whereNull('handoff_job_id');
    }

    /** Asks Traefik what it routes, taking it over first (which changes nothing about it) when ServerOS doesn't run it yet. */
    private function ask(Import $import, User $user, Machine $machine): void
    {
        $traefik = DokploySwitch::traefik($machine);
        if ($traefik !== null && ($traefik['details']['managed'] ?? null) !== 'true') {
            $job = $this->queue->queue($machine, $user, 'adopt', ['type' => 'adopt', 'service' => (string) $traefik['key'], 'dry_run' => false], (string) $traefik['key']);
            Import::query()->whereKey($import->id)->update(['handoff_state' => 'checking', 'handoff_job_id' => $job->id, 'updated_at' => now()]);
            $import->refresh();
            $this->settle($job);

            return;
        }
        $this->exec($import, $user, $machine, 'checking', self::routersCommand(), 60);
    }

    /**
     * Sends a step's one-off container. It holds no data, so there's
     * nothing to snapshot before it runs again: the snapshot would only
     * fail when the last run's container is gone.
     *
     * @param  array<string, mixed>  $spec
     */
    private function runHelper(Machine $machine, User $user, array $spec): DaemonJob
    {
        return $this->queue->deploy($machine, $user, $spec, snapshot: false);
    }

    /**
     * The one-off container that runs a step: Compose, so the daemon runs it
     * and says when it's done.
     *
     * @return array<string, mixed>
     */
    private function helper(Import $import, string $command, bool $host = false): array
    {
        $service = ['image' => self::HELPER_IMAGE, 'restart' => 'no', 'volumes' => ['/var/run/docker.sock:/var/run/docker.sock'], 'command' => ['sh', '-c', $command]];
        if ($host) {
            $service += ['pid' => 'host', 'privileged' => true];
        }
        $file = Yaml::dump(['services' => ['handoff' => $service]], 8, 2);

        return [
            'type' => 'deploy',
            'service' => self::HELPER_PREFIX.$import->id,
            'repo' => '',
            'commit' => sha1("dokploy-handoff\n".$file),
            'files' => ['compose.yaml' => $file],
            'compose_file' => 'compose.yaml',
            'domains' => [],
            'port' => null,
        ];
    }

    /**
     * What Traefik routes on ports 80 and 443 that no moved app has: from its
     * API, every provider's HTTP routers but its own and ServerOS's switch
     * routes, by their literal hosts. A router whose hosts can't be read (a
     * pattern, or a path alone) counts too, as does any TCP router, which
     * ServerOS's proxy can't take over. Dokploy's own page, if it has a
     * domain, isn't one: it's on its port too.
     *
     * @return list<string>|null null when the answer isn't Traefik's
     */
    public function unknownDomains(Import $import, string $output): ?array
    {
        // Its answer: "http:", "tcp:" and "udp:", each with its routers, and "services:", where its HTTP routers send them.
        $parts = preg_split('/^(http|tcp|udp|services):\s*$/m', $output, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $sections = [];
        for ($i = 0; $i + 1 < count($parts); $i++) {
            if (in_array($parts[$i], ['http', 'tcp', 'udp', 'services'], true)) {
                $sections[$parts[$i]] = $parts[++$i];
            }
        }
        // All of it, or it isn't sure what stops with Traefik.
        if (! isset($sections['http'], $sections['tcp'], $sections['udp'], $sections['services'])) {
            return null;
        }
        $backends = [];
        foreach (self::json($sections['services']) ?? [['broken' => true]] as $service) {
            if (isset($service['broken'])) {
                return null;
            }
            $backends[(string) ($service['name'] ?? '')] = array_map(fn ($server) => is_array($server) ? (string) ($server['url'] ?? '') : '', (array) ($service['loadBalancer']['servers'] ?? []));
        }
        $routers = self::json($sections['http']);
        $others = $routers === null ? null : [];
        foreach (['tcp', 'udp'] as $protocol) {
            $found = self::json($sections[$protocol]);
            if ($found === null) {
                return null;
            }
            // Anything else Traefik routes stops with it, and ServerOS's proxy takes none of it over.
            foreach ($found as $router) {
                if (self::active($router)) {
                    $others[] = self::t('the :protocol router :name (:rule)', ['protocol' => strtoupper($protocol), 'name' => (string) ($router['name'] ?? ''), 'rule' => (string) ($router['rule'] ?? '')]);
                }
            }
        }
        if ($routers === null || $others === null) {
            return null;
        }
        $machine = $import->machine;
        // Each moved domain, with the Dokploy apps (by appName) it may be sent to.
        $owners = [];
        foreach ($machine === null ? [] : $this->plan($import, $machine)['targets'] as $target) {
            foreach ($target['domains'] as $domain) {
                $owners[$domain][] = $target['appName'];
            }
        }
        // Every app Dokploy has here, longest name first: a service is the app whose whole name starts it ("shop-storefront-…" is
        // shop-storefront's, not shop's).
        $apps = array_values(array_unique(array_filter(array_map(fn (array $service) => $service['appName'], self::services($import->snapshot ?? [])))));
        usort($apps, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        // The app a router sends its domains to, as Dokploy sets them up: an app's routes (file) go to "<app>-service-<n>", whose
        // servers are all http://<app>:<port>; a Compose app's (Docker labels) to "<app>-<n>-<service>", on its containers' addresses,
        // which name nothing, so the label Dokploy writes is what ties them. Anything else (another app's, one an export left out,
        // or a service of its own) isn't shown to be the moved app's.
        $appOf = function (array $router) use ($apps, $backends): ?string {
            $provider = strtolower((string) ($router['provider'] ?? ''));
            $service = is_string($router['service'] ?? null) ? $router['service'] : '';
            $qualified = str_contains($service, '@') ? $service : $service.'@'.$provider;
            foreach ($apps as $app) {
                $quoted = preg_quote($app, '/');
                if ($provider === 'file' && preg_match('/^'.$quoted.'-service-\d+@file$/i', $qualified) === 1) {
                    $servers = $backends[$qualified] ?? [];

                    return $servers !== [] && collect($servers)->every(fn (string $url) => strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower($app)) ? $app : null;
                }
                if (in_array($provider, ['docker', 'swarm'], true) && preg_match('/^'.$quoted.'-\d+-[a-z0-9_.-]+@'.$provider.'$/i', $qualified) === 1) {
                    return $app;
                }
            }

            return null;
        };
        foreach ($routers as $router) {
            if (! self::active($router)) {
                continue;
            }
            $name = (string) ($router['name'] ?? '');
            // On an entry point of its own (another port), it stops with Traefik and nothing takes it over. What it's on is what
            // Traefik says it uses: a router naming none is on every one there is, which this can't see.
            $using = (array) ($router['using'] ?? $router['entryPoints'] ?? []);
            $entryPoints = array_values(array_diff($using, ['web', 'websecure']));
            if ($using === [] || $entryPoints !== []) {
                $others[] = $using === []
                    ? self::t('the router :name (on every entry point)', ['name' => $name])
                    : self::t('the router :name on :entrypoints', ['name' => $name, 'entrypoints' => implode(', ', $entryPoints)]);

                continue;
            }
            // ServerOS's own switch routes for this import go to the apps that take the domains anyway; another import's are checked like any.
            // Only the ones in the file provider are ServerOS's or Dokploy's own: anyone can give a container's router a name like them.
            if ((str_starts_with($name, "serveros-import-{$import->id}-") && str_ends_with($name, '@file')) || in_array($name, ['dokploy-router-app@file', 'dokploy-router-app-secure@file'], true)) {
                continue;
            }
            $rule = (string) ($router['rule'] ?? '');
            // Strings set aside first, so a matcher's text inside one (a header's value, say) isn't read as a matcher.
            $strings = [];
            $masked = (string) preg_replace_callback('/`[^`]*`|"(?:[^"\\\\]|\\\\.)*"/', function (array $m) use (&$strings) {
                $strings[] = substr($m[0], 1, -1);

                return "\x00".(count($strings) - 1)."\x00";
            }, $rule);
            preg_match_all('/\bHost(?:SNI)?\(([^)]*)\)/', $masked, $matches);
            $hosts = [];
            foreach ($matches[1] as $list) {
                preg_match_all('/\x00(\d+)\x00/', $list, $found);
                $hosts = [...$hosts, ...array_map(fn (string $n) => $strings[(int) $n], $found[1])];
            }
            // Every branch has to be held to its hosts: one that isn't (a path alone, a pattern, a negation) reaches other domains too.
            $loose = array_filter(explode('||', $masked), fn (string $branch) => preg_match('/\bHost(?:SNI)?\(/', $branch) !== 1);
            // And nothing but its hosts: a path, a header or a method makes it part of a domain, whose rest may be another app's.
            // PathPrefix(`/`) is all of it.
            $rest = (string) preg_replace_callback('/\bPathPrefix\(\s*\x00(\d+)\x00\s*\)/', fn (array $m) => $strings[(int) $m[1]] === '/' ? '' : $m[0], $masked);
            $rest = trim((string) preg_replace(['/\bHost(?:SNI)?\([^)]*\)/', '/\|\||&&|[()\s]/'], '', $rest));
            if ($hosts === [] || $loose !== [] || $rest !== '' || str_contains($masked, 'HostRegexp') || str_contains($masked, '!')) {
                $others[] = self::t('the router :name (:rule)', ['name' => $name, 'rule' => $rule]);

                continue;
            }
            // A moved domain counts only where Traefik sends it to the app that moved with it: its service, which
            // Dokploy names after the app. Another app's (on a higher priority router, say) isn't what ServerOS's proxy serves.
            // One that doesn't say where it sends them can't be shown to send them there.
            $app = $appOf($router);
            foreach ($hosts as $host) {
                $host = strtolower($host);
                if (! isset($owners[$host])) {
                    $others[] = $host;
                } elseif ($app === null || ! in_array($app, $owners[$host], true)) {
                    $others[] = self::t('the router :name, sending :domain to another app', ['name' => $name, 'domain' => $host]);
                }
            }
        }

        return array_values(array_unique($others));
    }

    /**
     * Routers in a piece of Traefik's answer, or null when it isn't one.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function json(string $text): ?array
    {
        $start = strpos($text, '[');
        $routers = $start === false ? null : json_decode(trim(substr($text, $start)), true);

        return is_array($routers) && array_is_list($routers) ? array_values(array_filter($routers, 'is_array')) : null;
    }

    /**
     * Whether a router is one Traefik serves for someone: enabled, and not
     * one of its own (its API, dashboard and certificate challenges).
     *
     * @param  array<string, mixed>  $router
     */
    private static function active(array $router): bool
    {
        return ($router['provider'] ?? '') !== 'internal' && ($router['status'] ?? 'enabled') !== 'disabled';
    }

    /**
     * Traefik's routes in an answer, as the stop compares them: up to its
     * services, whitespace aside, so the job log's lines and its own output agree.
     */
    public static function fingerprint(string $answer): string
    {
        $routes = preg_split('/^services:\s*$/m', $answer, 2)[0] ?? $answer;

        return hash('sha256', (string) preg_replace('/[ \t\r\n]+/', '', $routes));
    }

    /** Asks Traefik's API, in its container, for every router it has (HTTP, TCP and UDP), and where its HTTP routers send them. */
    public static function routersCommand(): string
    {
        return self::apiCommand(['http' => 'http/routers', 'tcp' => 'tcp/routers', 'udp' => 'udp/routers', 'services' => 'http/services']);
    }

    /**
     * Its routers alone, as the stop compares them: the services also say
     * whether each server is up, which can change from one moment to the
     * next without a route changing.
     */
    public static function routesCommand(): string
    {
        return self::apiCommand(['http' => 'http/routers', 'tcp' => 'tcp/routers', 'udp' => 'udp/routers']);
    }

    /**
     * Chained, so one that fails fails the whole, and Traefik isn't stopped.
     *
     * @param  array<string, string>  $parts
     */
    private static function apiCommand(array $parts): string
    {
        // A space after each comma, which keeps it JSON: the daemon masks what looks like a password in an address
        // ("://host:…@"), and compact JSON reads as one from a server's URL to the next "@file".
        return implode(' && ', array_merge(...array_map(fn (string $label, string $path) => [
            "echo \"{$label}:\"",
            "wget -q -T 10 -O /tmp/serveros-traefik.json \"http://127.0.0.1:8080/api/{$path}?per_page=10000\"",
            'sed "s/,/, /g" /tmp/serveros-traefik.json',
            'echo',
        ], array_keys($parts), $parts)));
    }

    /** Runs a command in Traefik's container. */
    private function exec(Import $import, User $user, Machine $machine, string $state, string $command, int $timeout): void
    {
        $traefik = DokploySwitch::traefik($machine);
        if ($traefik === null) {
            throw new RuntimeException(__('Dokploy’s Traefik isn’t running on :machine, so there’s nothing to hand over.', ['machine' => $machine->name]));
        }
        $job = $this->queue->queue($machine, $user, 'service_exec', [
            'type' => 'service_exec',
            'service' => (string) $traefik['key'],
            'command' => $command,
            'timeout_secs' => $timeout,
        ], (string) $traefik['key'], $timeout + 60);
        Import::query()->whereKey($import->id)->update(['handoff_state' => $state, 'handoff_job_id' => $job->id, 'updated_at' => now()]);
        $import->refresh();
        $this->settle($job);
    }

    /**
     * Moves the import to $to in one statement, when it's in one of $from (or
     * has had no handoff, when $none, or is stuck where it is, when $stale).
     * False when another request got there first.
     *
     * @param  list<string>  $from
     */
    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $set  more to write in the same statement
     */
    private function claim(Import $import, array $from, string $to, bool $stale, bool $none = false, ?\Closure $also = null, array $set = []): bool
    {
        $state = $import->handoff_state;
        $job = $import->handoff_job_id;
        $seen = $import->updated_at;
        $claimed = Import::query()->whereKey($import->id)
            ->when($also !== null, fn ($q) => $q->where($also))
            ->where(function ($q) use ($from, $stale, $state, $job, $seen, $none) {
                $q->whereIn('handoff_state', $from);
                if ($none) {
                    $q->orWhereNull('handoff_state');
                }
                if ($stale && $state !== null && $seen !== null) {
                    $q->orWhere(fn ($q) => $q->where('handoff_state', $state)->where('updated_at', $seen)
                        ->where(fn ($q) => $job === null ? $q->whereNull('handoff_job_id') : $q->where('handoff_job_id', $job)));
                }
            })
            ->update([
                ...$set,
                'handoff_state' => $to, 'handoff_job_id' => null, 'handoff_attempt' => self::attempt(), 'updated_at' => now(),
                // Stuck once Traefik may have stopped: it counts as handed over until it has the ports back.
                ...($stale && in_array($state, ['freeing', 'routing', 'restoring'], true) && $import->handed_at === null ? ['handed_at' => now()] : []),
            ]);
        $import->refresh();

        return $claimed === 1;
    }

    /**
     * Writes what a job said, only while the import still waits on that job
     * in $from (or on none, for a step of its own).
     *
     * @param  array<string, mixed>  $set
     */
    private function record(Import $import, ?DaemonJob $job, string $from, array $set): bool
    {
        $recorded = Import::query()->whereKey($import->id)->where('handoff_state', $from)
            ->where(fn ($q) => $job === null ? $q : $q->where('handoff_job_id', $job->id))
            ->update([...$set, 'updated_at' => now()]);
        $import->refresh();

        return $recorded === 1;
    }

    /** Whether a handoff said to be underway is stuck: its jobs are over without word, or gone. */
    public function stale(Import $import): bool
    {
        if (! in_array($import->handoff_state, self::BUSY, true)) {
            return false;
        }
        $longAgo = $import->updated_at === null || $import->updated_at->lt(now()->subMinutes(5));
        $ids = $import->handoff_state === 'routing'
            ? $import->items()->whereIn('handoff_state', ['guarding', 'locking', 'routing'])->whereNotNull('handoff_job_id')->pluck('handoff_job_id')->all()
            : array_filter([$import->handoff_job_id]);
        if ($ids === []) {
            return $longAgo;
        }

        // One the machine never answered, quiet for longer than its whole time, isn't running either.
        return $longAgo && ! DaemonJob::query()->whereKey($ids)->get()->contains(fn (DaemonJob $job) => ($job->isActive() && ! $job->isStale())
            || ($job->state === 'cancelled' && $job->updated_at?->gt(now()->subSeconds(self::TIMEOUT))));
    }

    /** A job the machine finished before anything was linked to it. */
    private function settle(DaemonJob $job): void
    {
        $job->refresh();
        if (! $job->isActive()) {
            $this->jobFinished($job);
        }
    }

    private static function why(DaemonJob $job): string
    {
        $message = is_string($job->error['message'] ?? null) ? $job->error['message'] : null;
        // A step of the handoff's own says why it stopped in its last lines, plainer than how its container exited.
        $said = array_values(array_filter((array) ($job->error['output_tail'] ?? []), 'is_string'));
        if ($said !== [] && str_starts_with((string) $job->service, self::HELPER_PREFIX)) {
            return implode("\n", array_slice($said, -3));
        }

        return $message ?? (implode("\n", array_slice(ServiceView::output($job), -6)) ?: __('it stopped (:state).', ['state' => $job->state]));
    }

    /**
     * A translated line, as a string.
     *
     * @param  array<string, string>  $replace
     */
    private static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }

    /**
     * Where an app behind basic auth waits for its login. Not guessable, since
     * until the login lands the app answers there without one; kept on the
     * item, so it's the same each time.
     */
    private function placeholder(ImportItem $item): string
    {
        $label = trim(substr((string) preg_replace('/[^a-z0-9-]/', '-', strtolower((string) $item->service)), 0, 40), '-') ?: 'app';
        ImportItem::query()->whereKey($item->id)->whereNull('handoff_host')
            ->update(['handoff_host' => $label.'-'.bin2hex(random_bytes(8)).'.'.self::PLACEHOLDER]);

        return (string) $item->refresh()->handoff_host;
    }

    /** A new handoff attempt's token. */
    private static function attempt(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function machine(Import $import): Machine
    {
        $machine = $import->machine;
        if ($machine === null) {
            throw new RuntimeException(__('Choose the machine to move it to first.'));
        }
        // Still the workspace's, and able to take work, before anything is sent to it.
        DokployMove::assertOwnMachine($import, $machine);
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            throw new RuntimeException($reason);
        }
        if (! DaemonJobQueue::canExecEnv($machine) || ! DaemonJobQueue::canDeployBuild($machine) || ! DaemonJobQueue::canSetSiteOptions($machine)) {
            throw new RuntimeException(__(':machine’s daemon is too old to hand the ports over. It updates itself, or run “sudo serverosd update” on the machine.', ['machine' => $machine->name]));
        }

        return $machine;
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
