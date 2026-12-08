<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;
use App\Models\Integration;
use App\Models\IntegrationDnsRecord;
use App\Models\Machine;
use App\Models\User;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployRequest;
use App\Support\Integrations\Cloudflare\CloudflareClient;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Integrations\Cloudflare\CloudflareProvider;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\IntegrationProviders;
use Illuminate\Support\Facades\Cache;

/**
 * Cloudflare load balancing for scaled apps whose domain lives in a connected
 * Cloudflare account:
 *
 * - Full mode (`cloudflare_lb`): when the account & token support Cloudflare
 *   Load Balancing, manages an Account Monitor (using the app's health check),
 *   a weighted Origin Pool (weights proportional to copies on each machine,
 *   supporting public IPs and Cloudflare Tunnel targets), and Zone Load
 *   Balancers for the app's domains.
 * - Free fallback (`cloudflare_dns`): when Cloudflare Load Balancing isn't
 *   enabled on the account or the token only has DNS Edit, manages multiple
 *   proxied (orange-cloud) A/AAAA records (one per serving machine) with
 *   Cloudflare's automatic Zero-Downtime Failover.
 *
 * Origin TLS supports ACME DNS-01 via the existing Bearer token (default),
 * optional pasted Origin CA cert/key, or Cloudflare Tunnel per node.
 */
final class CloudflareLoadBalancerDriver extends LoadBalancerDriver
{
    public const string KEY = 'cloudflare';

    public const string MODE_LB = 'cloudflare_lb';

    public const string MODE_DNS = 'cloudflare_dns';

    public const array STEERING_POLICIES = ['off', 'dynamic_latency', 'geo'];

    public const array SESSION_AFFINITIES = ['none', 'cookie', 'ip_cookie'];

    public const array TLS_MODES = ['dns01', 'origin_ca', 'tunnel'];

    private const string DNS_COMMENT = 'Managed by ServerOS (load balanced)';

    private const int CAPABILITY_MINUTES = 10;

    public function __construct(private readonly CloudflareDns $dns) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return self::t('Cloudflare');
    }

    public function description(): string
    {
        return self::t('Uses Cloudflare Load Balancing with active health checks and weighted origins, or falls back to free proxied multi-origin DNS.');
    }

    public function needsMultiEntry(): bool
    {
        return true;
    }

    public function available(Machine $entry, string $app): array
    {
        if (! $this->dns->connected($entry->workspace_id)) {
            return [
                'usable' => false,
                'reason' => self::t('Connect a Cloudflare account in Integrations to load balance through Cloudflare.'),
                'details' => [],
            ];
        }

        $domains = $this->plainDomains($entry, $app);
        if ($domains === []) {
            return [
                'usable' => false,
                'reason' => self::t('Add a non-wildcard domain to :app to load balance through Cloudflare.', ['app' => $app]),
                'details' => [],
            ];
        }

        $match = $this->dns->zoneFor($entry->workspace_id, $domains[0]);
        if ($match === null) {
            return [
                'usable' => false,
                'reason' => self::t(':domain isn’t in a connected Cloudflare zone.', ['domain' => $domains[0]]),
                'details' => [],
            ];
        }

        $integration = $match['integration'];
        $zone = $match['zone'];
        try {
            $accountId = $this->accountId($integration, $zone);
            $hasLb = $accountId !== null && $this->supportsLoadBalancing($integration, $accountId);
        } catch (IntegrationFailed) {
            // Cloudflare didn't answer: shown as it was last synced.
            $row = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
            $hasLb = $row?->mode === self::MODE_LB;
        }

        return [
            'usable' => true,
            'reason' => null,
            'details' => [
                'integrationId' => $integration->id,
                'account' => $integration->label,
                'zone' => $zone['name'],
                'mode' => $hasLb ? self::MODE_LB : self::MODE_DNS,
                'hasLoadBalancing' => $hasLb,
                'fallbackReason' => $hasLb
                    ? null
                    : self::t('Cloudflare Load Balancing isn’t enabled on this token or account, so ServerOS will use free proxied multi-origin DNS with automatic failover.'),
            ],
        ];
    }

    public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult
    {
        $domains = $this->plainDomains($entry, $app);
        if ($domains === []) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::MODE_DNS,
                error: self::t(':app has no plain domain to load balance at Cloudflare.', ['app' => $app]),
                config: $lb->config ?? [],
            );
        }

        $match = $this->dns->zoneFor($entry->workspace_id, $domains[0]);
        if ($match === null) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::MODE_DNS,
                error: self::t(':domain isn’t in a connected Cloudflare zone.', ['domain' => $domains[0]]),
                config: $lb->config ?? [],
            );
        }

        $integration = $match['integration'];
        $zone = $match['zone'];
        $client = $this->client($integration);

        $healthyOrigins = array_values(array_filter(
            $origins,
            fn (LoadBalancerOrigin $origin) => $origin->healthy && $origin->replicas > 0 && $origin->publicTarget() !== null,
        ));
        if ($healthyOrigins === []) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: $lb->mode ?? self::MODE_DNS,
                integrationId: $integration->id,
                hostname: $domains[0],
                error: self::t('None of the machines serving :app have a public address or Cloudflare Tunnel.', ['app' => $app]),
                config: $lb->config ?? [],
            );
        }

        $preferDns = (bool) (($lb->config ?? [])['force_dns_fallback'] ?? false);
        // Only a definite "no" (a permission or entitlement refusal) moves it
        // to DNS: a rate limit or an outage while asking keeps what runs now.
        try {
            $accountId = $this->accountId($integration, $zone);
            $canLb = ! $preferDns && $accountId !== null && $this->supportsLoadBalancing($integration, $accountId);
        } catch (IntegrationFailed $e) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: $lb->mode ?? self::MODE_DNS,
                integrationId: $integration->id,
                externalId: $lb->external_id,
                poolId: $lb->pool_id,
                monitorId: $lb->monitor_id,
                hostname: $domains[0],
                error: $e->getMessage(),
                config: $lb->config ?? [],
            );
        }

        if ($canLb) {
            try {
                return $this->syncLoadBalancer($lb, $entry, $app, $integration, $client, $accountId, $zone, $domains, $healthyOrigins);
            } catch (IntegrationFailed $e) {
                // Only fall back to free proxied multi-origin DNS on permission/entitlement errors, never 5xx/rate limits.
                if ($e->reason === IntegrationFailed::PERMISSION) {
                    $this->rememberCapability($integration, $accountId, false);
                    $this->cleanupZoneLoadBalancers($lb, $client);

                    return $this->syncMultiOriginDns($lb, $entry, $app, $integration, $client, $zone, $domains, $healthyOrigins, $e->getMessage());
                }

                return new LoadBalancerSyncResult(
                    state: AppLoadBalancer::FAILED,
                    mode: self::MODE_LB,
                    integrationId: $integration->id,
                    externalId: $lb->external_id,
                    poolId: $lb->pool_id,
                    monitorId: $lb->monitor_id,
                    hostname: $domains[0],
                    error: $e->getMessage(),
                    config: $lb->config ?? [],
                );
            }
        }

        // If switching back from Cloudflare LB to DNS mode, remove stale Zone LB/pool/monitor first so DNS records take effect.
        if ($lb->mode === self::MODE_LB || $lb->external_id !== null || $lb->pool_id !== null || $lb->monitor_id !== null) {
            $this->cleanupZoneLoadBalancers($lb, $client);
        }

        return $this->syncMultiOriginDns($lb, $entry, $app, $integration, $client, $zone, $domains, $healthyOrigins);
    }

    public function remove(AppLoadBalancer $lb, Machine $entry, string $app, ?User $user = null): void
    {
        $integration = $lb->integration;
        if ($integration === null || $integration->workspace_id !== $entry->workspace_id) {
            return;
        }
        $client = $this->client($integration);
        $this->cleanupZoneLoadBalancers($lb, $client);
        $config = $lb->config ?? [];
        $zoneId = is_string($config['zone_id'] ?? null) ? $config['zone_id'] : null;

        // 3. Delete any extra multi-origin DNS records created in fallback mode
        $dnsRecords = is_array($config['dns_records'] ?? null) ? $config['dns_records'] : [];
        if ($zoneId !== null) {
            foreach ($dnsRecords as $recordId) {
                if (is_string($recordId) && $recordId !== '') {
                    $this->ignoreMissing(fn () => $client->delete('zones/'.rawurlencode($zoneId).'/dns_records/'.rawurlencode($recordId)));
                }
            }
        }

        // Re-point the domain back to the single entry machine when the app still exists.
        $domains = $this->plainDomains($entry, $app);
        if ($domains !== [] && AppDeploys::spec($entry, $app) !== null) {
            $this->dns->point($entry, $app, $domains, user: $user);
        }
    }

    public function props(AppLoadBalancer $lb, Machine $entry, string $app, array $origins): array
    {
        $config = $lb->config ?? [];

        return [
            'mode' => $lb->mode ?? self::MODE_DNS,
            'zone' => $config['zone_name'] ?? null,
            'steering' => $config['steering'] ?? 'off',
            'sessionAffinity' => $config['session_affinity'] ?? 'none',
            'tlsMode' => $config['tls_mode'] ?? 'dns01',
            'hasOriginCa' => $lb->hasOriginCa(),
            'fallbackNotice' => $config['fallback_notice'] ?? null,
        ];
    }

    /**
     * Full Cloudflare Load Balancing: Monitor + weighted Origin Pool + Zone LB(s).
     *
     * @param  array{id: string, name: string, status: string, account: string|null, account_id: string|null}  $zone
     * @param  list<string>  $domains
     * @param  list<LoadBalancerOrigin>  $origins
     */
    private function syncLoadBalancer(
        AppLoadBalancer $lb,
        Machine $entry,
        string $app,
        Integration $integration,
        CloudflareClient $client,
        string $accountId,
        array $zone,
        array $domains,
        array $origins,
    ): LoadBalancerSyncResult {
        $config = $lb->config ?? [];
        $spec = AppDeploys::spec($entry, $app) ?? [];
        $healthPath = is_string($spec['health']['path'] ?? null) && $spec['health']['path'] !== '' ? $spec['health']['path'] : '/';
        $expected = is_int($spec['health']['expected_status'] ?? null) && $spec['health']['expected_status'] > 0
            ? (string) $spec['health']['expected_status']
            : '2xx';
        $tlsMode = is_string($config['tls_mode'] ?? null) && in_array($config['tls_mode'], self::TLS_MODES, true) ? $config['tls_mode'] : 'dns01';
        $allTunnels = collect($origins)->every(fn (LoadBalancerOrigin $o) => $o->tunnelTarget !== null);

        // 1. Upsert Account Monitor
        $monitorPayload = [
            'type' => $allTunnels ? 'https' : 'https',
            'description' => "ServerOS: {$app} ({$entry->name})",
            'method' => 'GET',
            'path' => $healthPath,
            'expected_codes' => $expected,
            'interval' => 60,
            'retries' => 2,
            'timeout' => 5,
            'allow_insecure' => $tlsMode === 'origin_ca',
            'header' => ['Host' => [$domains[0]]],
        ];
        $monitorId = $lb->monitor_id;
        if (is_string($monitorId) && $monitorId !== '') {
            try {
                $client->put('accounts/'.rawurlencode($accountId).'/load_balancers/monitors/'.rawurlencode($monitorId), $monitorPayload);
            } catch (IntegrationFailed $e) {
                if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                    throw $e;
                }
                $monitorId = null;
            }
        }
        // Where they're made, saved at once: a later step failing never loses them.
        $this->persist($lb, ['integration_id' => $integration->id, 'mode' => self::MODE_LB], ['zone_id' => $zone['id'], 'zone_name' => $zone['name'], 'account_id' => $accountId]);
        if ($monitorId === null || $monitorId === '') {
            $made = (array) ($client->post('accounts/'.rawurlencode($accountId).'/load_balancers/monitors', $monitorPayload)['result'] ?? []);
            $monitorId = is_string($made['id'] ?? null) ? $made['id'] : throw new IntegrationFailed(self::t('Cloudflare didn’t return a monitor ID.'));
            $this->persist($lb, ['monitor_id' => $monitorId]);
        }

        // 2. Upsert Account Origin Pool (weights proportional to replicas on each machine)
        $poolOrigins = array_map(fn (LoadBalancerOrigin $origin) => [
            'name' => preg_replace('/[^A-Za-z0-9_-]/', '-', $origin->machineName) ?: 'machine-'.$origin->machineId,
            'address' => (string) $origin->publicTarget(),
            'enabled' => true,
            'weight' => max(0.01, min(1.0, round($origin->weight, 2))),
            'header' => ['Host' => [$domains[0]]],
        ], $origins);

        $poolPayload = [
            'name' => $this->poolName($entry, $app),
            'description' => "ServerOS pool for {$app}",
            'enabled' => true,
            'minimum_origins' => 1,
            'monitor' => $monitorId,
            'origins' => $poolOrigins,
        ];
        $poolId = $lb->pool_id;
        if (is_string($poolId) && $poolId !== '') {
            try {
                $client->put('accounts/'.rawurlencode($accountId).'/load_balancers/pools/'.rawurlencode($poolId), $poolPayload);
            } catch (IntegrationFailed $e) {
                if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                    throw $e;
                }
                $poolId = null;
            }
        }
        if ($poolId === null || $poolId === '') {
            $made = (array) ($client->post('accounts/'.rawurlencode($accountId).'/load_balancers/pools', $poolPayload)['result'] ?? []);
            $poolId = is_string($made['id'] ?? null) ? $made['id'] : throw new IntegrationFailed(self::t('Cloudflare didn’t return a pool ID.'));
            $this->persist($lb, ['pool_id' => $poolId]);
        }

        // 3. Upsert Zone Load Balancer for each domain belonging to this zone before removing fallback DNS.
        $steering = is_string($config['steering'] ?? null) && in_array($config['steering'], self::STEERING_POLICIES, true) ? $config['steering'] : 'off';
        $affinity = is_string($config['session_affinity'] ?? null) && in_array($config['session_affinity'], self::SESSION_AFFINITIES, true) ? $config['session_affinity'] : 'none';
        $existingIds = is_array($config['load_balancer_ids'] ?? null) ? $config['load_balancer_ids'] : [];
        $activeIds = [];

        foreach ($domains as $hostname) {
            $match = $this->dns->zoneFor($entry->workspace_id, $hostname);
            if ($match === null || $match['zone']['id'] !== $zone['id']) {
                continue;
            }

            $lbPayload = [
                'name' => $hostname,
                'description' => "ServerOS load balancer for {$app}",
                'proxied' => true,
                'enabled' => true,
                'default_pools' => [$poolId],
                'fallback_pool' => $poolId,
                'steering_policy' => $steering,
                'session_affinity' => $affinity,
            ];
            $existing = is_string($existingIds[$hostname] ?? null) ? $existingIds[$hostname] : ($hostname === $domains[0] ? $lb->external_id : null);
            if (is_string($existing) && $existing !== '') {
                try {
                    $client->put('zones/'.rawurlencode($zone['id']).'/load_balancers/'.rawurlencode($existing), $lbPayload);
                    $activeIds[$hostname] = $existing;
                    $this->clearConflictingManagedDns($entry, $app, $hostname, $client);

                    continue;
                } catch (IntegrationFailed $e) {
                    if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                        throw $e;
                    }
                }
            }
            $made = (array) ($client->post('zones/'.rawurlencode($zone['id']).'/load_balancers', $lbPayload)['result'] ?? []);
            $activeIds[$hostname] = is_string($made['id'] ?? null) ? $made['id'] : throw new IntegrationFailed(self::t('Cloudflare didn’t return a load balancer ID.'));
            $this->persist($lb, $hostname === $domains[0] ? ['external_id' => $activeIds[$hostname]] : [], ['load_balancer_ids' => [...$existingIds, ...$activeIds]]);
            $this->clearConflictingManagedDns($entry, $app, $hostname, $client);
        }

        // Remove ServerOS-created multi-origin DNS fallback records only after
        // Zone LBs are live. Records Cloudflare wouldn't delete are kept to try again.
        $leftRecords = $this->cleanupFallbackDnsRecords($client, $zone['id'], $config);

        // Remove stale Zone LBs for domains the app dropped; one that won't go stays listed.
        $kept = $activeIds;
        foreach ($existingIds as $oldHost => $oldId) {
            if (! isset($activeIds[$oldHost]) && is_string($oldId) && $oldId !== ''
                && ! $this->deleted(fn () => $client->delete('zones/'.rawurlencode($zone['id']).'/load_balancers/'.rawurlencode($oldId)))) {
                $kept[$oldHost] = $oldId;
            }
        }

        return new LoadBalancerSyncResult(
            state: AppLoadBalancer::ACTIVE,
            mode: self::MODE_LB,
            integrationId: $integration->id,
            externalId: $activeIds[$domains[0]] ?? null,
            poolId: $poolId,
            monitorId: $monitorId,
            hostname: $domains[0],
            address: $domains[0],
            config: [
                ...$config,
                'zone_id' => $zone['id'],
                'zone_name' => $zone['name'],
                'account_id' => $accountId,
                'steering' => $steering,
                'session_affinity' => $affinity,
                'tls_mode' => $tlsMode,
                'load_balancer_ids' => $kept,
                'dns_records' => $leftRecords,
                'fallback_notice' => null,
            ],
        );
    }

    /**
     * Automatic free fallback: multiple proxied (orange-cloud) A/AAAA records
     * (one per serving machine) so Cloudflare performs round-robin + passive
     * Zero-Downtime Failover with only the DNS Edit scope.
     *
     * @param  array{id: string, name: string, status: string, account: string|null, account_id: string|null}  $zone
     * @param  list<string>  $domains
     * @param  list<LoadBalancerOrigin>  $origins
     */
    private function syncMultiOriginDns(
        AppLoadBalancer $lb,
        Machine $entry,
        string $app,
        Integration $integration,
        CloudflareClient $client,
        array $zone,
        array $domains,
        array $origins,
        ?string $fallbackNotice = null,
    ): LoadBalancerSyncResult {
        $config = $lb->config ?? [];
        $tlsMode = is_string($config['tls_mode'] ?? null) && in_array($config['tls_mode'], self::TLS_MODES, true) ? $config['tls_mode'] : 'dns01';
        $managed = [];

        try {
            foreach ($domains as $hostname) {
                $match = $this->dns->zoneFor($entry->workspace_id, $hostname);
                if ($match === null || $match['zone']['id'] !== $zone['id']) {
                    continue;
                }
                $existing = $client->all('zones/'.rawurlencode($zone['id']).'/dns_records', ['name.exact' => $hostname]);
                $want = [];
                foreach ($origins as $origin) {
                    $target = $origin->publicTarget();
                    if ($target === null) {
                        continue;
                    }
                    $type = $origin->tunnelTarget !== null ? 'CNAME' : (str_contains($target, ':') ? 'AAAA' : 'A');
                    $want[$type.'|'.$target] = ['type' => $type, 'content' => $target];
                }
                // CNAME cannot coexist with multiple records on the same hostname: keep first tunnel if mixed.
                if (collect($want)->contains(fn (array $w) => $w['type'] === 'CNAME')) {
                    $firstCname = collect($want)->first(fn (array $w) => $w['type'] === 'CNAME');
                    $want = $firstCname !== null ? ['CNAME|'.$firstCname['content'] => $firstCname] : [];
                }

                $kept = [];
                foreach ($existing as $rec) {
                    $recId = is_string($rec['id'] ?? null) ? $rec['id'] : null;
                    $recType = (string) ($rec['type'] ?? '');
                    $recContent = (string) ($rec['content'] ?? '');
                    $key = $recType.'|'.$recContent;
                    if ($recId === null || ! in_array($recType, ['A', 'AAAA', 'CNAME'], true)) {
                        continue;
                    }
                    if (isset($want[$key])) {
                        if (! (bool) ($rec['proxied'] ?? false)) {
                            $client->patch('zones/'.rawurlencode($zone['id']).'/dns_records/'.rawurlencode($recId), ['proxied' => true]);
                        }
                        $kept[$key] = $recId;
                        if (($rec['comment'] ?? null) === self::DNS_COMMENT) {
                            $managed[] = $recId;
                        }
                    } elseif (($rec['comment'] ?? null) === self::DNS_COMMENT || ($rec['comment'] ?? null) === CloudflareDns::COMMENT) {
                        $client->delete('zones/'.rawurlencode($zone['id']).'/dns_records/'.rawurlencode($recId));
                    }
                }

                foreach ($want as $key => $spec) {
                    if (isset($kept[$key])) {
                        continue;
                    }
                    $made = (array) ($client->post('zones/'.rawurlencode($zone['id']).'/dns_records', [
                        'type' => $spec['type'],
                        'name' => $hostname,
                        'content' => $spec['content'],
                        'ttl' => 1,
                        'proxied' => true,
                        'comment' => self::DNS_COMMENT,
                    ])['result'] ?? []);
                    if (is_string($made['id'] ?? null)) {
                        $managed[] = $made['id'];
                    }
                }
            }
        } catch (IntegrationFailed $e) {
            return new LoadBalancerSyncResult(
                state: AppLoadBalancer::FAILED,
                mode: self::MODE_DNS,
                integrationId: $integration->id,
                hostname: $domains[0],
                error: $e->getMessage(),
                config: $config,
            );
        }

        return new LoadBalancerSyncResult(
            state: AppLoadBalancer::ACTIVE,
            mode: self::MODE_DNS,
            integrationId: $integration->id,
            hostname: $domains[0],
            address: implode(', ', array_values(array_unique(array_filter(array_map(fn (LoadBalancerOrigin $o) => $o->publicTarget(), $origins))))),
            config: [
                ...$config,
                'zone_id' => $zone['id'],
                'zone_name' => $zone['name'],
                'account_id' => $zone['account_id'],
                'tls_mode' => $tlsMode,
                'dns_records' => array_values(array_unique($managed)),
                'fallback_notice' => $fallbackNotice ?? self::t('Using free Cloudflare proxied multi-origin DNS (Cloudflare Load Balancing isn’t enabled on this token or account).'),
            ],
        );
    }

    /**
     * Whether this Cloudflare account & API token can manage Load Balancers.
     * Cached briefly so page loads don't hit Cloudflare on every poll.
     *
     * @throws IntegrationFailed when Cloudflare couldn't say (rate limits, outages)
     */
    public function supportsLoadBalancing(Integration $integration, string $accountId, bool $fresh = false): bool
    {
        $key = 'integrations:cloudflare:lb:'.$integration->id.':'.$accountId;
        if ($fresh) {
            Cache::forget($key);
        }
        $cached = Cache::get($key);
        if (is_bool($cached)) {
            return $cached;
        }
        try {
            $this->client($integration)->get('accounts/'.rawurlencode($accountId).'/load_balancers/pools', ['per_page' => 1]);
            $this->rememberCapability($integration, $accountId, true);

            return true;
        } catch (IntegrationFailed $e) {
            // Only a permission or entitlement refusal says it's unsupported;
            // a rate limit or outage says nothing, so it's thrown on.
            if ($e->reason !== IntegrationFailed::PERMISSION) {
                throw $e;
            }
            $this->rememberCapability($integration, $accountId, false);

            return false;
        }
    }

    private function cleanupZoneLoadBalancers(AppLoadBalancer $lb, CloudflareClient $client): void
    {
        $config = $lb->config ?? [];
        $zoneId = is_string($config['zone_id'] ?? null) ? $config['zone_id'] : null;
        $accountId = is_string($config['account_id'] ?? null) ? $config['account_id'] : null;

        $lbIds = array_values(array_unique(array_filter([
            $lb->external_id,
            ...(is_array($config['load_balancer_ids'] ?? null) ? array_values($config['load_balancer_ids']) : []),
        ], 'is_string')));
        if ($zoneId !== null) {
            foreach ($lbIds as $id) {
                $this->ignoreMissing(fn () => $client->delete('zones/'.rawurlencode($zoneId).'/load_balancers/'.rawurlencode($id)));
            }
        }
        if ($accountId !== null) {
            if (is_string($lb->pool_id) && $lb->pool_id !== '') {
                $this->ignoreMissing(fn () => $client->delete('accounts/'.rawurlencode($accountId).'/load_balancers/pools/'.rawurlencode($lb->pool_id)));
            }
            if (is_string($lb->monitor_id) && $lb->monitor_id !== '') {
                $this->ignoreMissing(fn () => $client->delete('accounts/'.rawurlencode($accountId).'/load_balancers/monitors/'.rawurlencode($lb->monitor_id)));
            }
        }
        // All of it is gone (any failure above was thrown): forget it.
        $this->persist($lb, ['external_id' => null, 'pool_id' => null, 'monitor_id' => null], ['load_balancer_ids' => []]);
    }

    private function rememberCapability(Integration $integration, string $accountId, bool $supported): void
    {
        Cache::put('integrations:cloudflare:lb:'.$integration->id.':'.$accountId, $supported, now()->addMinutes(self::CAPABILITY_MINUTES));
    }

    /** @param  array{id: string, name: string, status: string, account: string|null, account_id: string|null}  $zone */
    private function accountId(Integration $integration, array $zone): ?string
    {
        if (is_string($zone['account_id'] ?? null) && $zone['account_id'] !== '') {
            return $zone['account_id'];
        }
        try {
            $id = $this->client($integration)->get('accounts', ['per_page' => 1])['result'][0]['id'] ?? null;

            return is_string($id) && $id !== '' ? $id : null;
        } catch (IntegrationFailed $e) {
            // A token that may not list accounts can't use Load Balancing; anything else is thrown on.
            if ($e->reason !== IntegrationFailed::PERMISSION) {
                throw $e;
            }

            return null;
        }
    }

    /** @return list<string> */
    private function plainDomains(Machine $entry, string $app): array
    {
        $spec = AppDeploys::spec($entry, $app) ?? [];

        return DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
    }

    private function poolName(Machine $entry, string $app): string
    {
        $safe = preg_replace('/[^a-z0-9_-]/', '-', strtolower($app)) ?: 'app';

        return substr("serveros-{$entry->id}-{$safe}", 0, 63);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string> the records still there
     */
    private function cleanupFallbackDnsRecords(CloudflareClient $client, string $zoneId, array $config): array
    {
        $left = [];
        foreach ((array) ($config['dns_records'] ?? []) as $recordId) {
            if (is_string($recordId) && $recordId !== ''
                && ! $this->deleted(fn () => $client->delete('zones/'.rawurlencode($zoneId).'/dns_records/'.rawurlencode($recordId)))) {
                $left[] = $recordId;
            }
        }

        return $left;
    }

    private function clearConflictingManagedDns(Machine $entry, string $app, string $hostname, CloudflareClient $client): void
    {
        $row = IntegrationDnsRecord::query()
            ->where('machine_id', $entry->id)
            ->where('service', $app)
            ->where('hostname', strtolower($hostname))
            ->first();
        if ($row === null) {
            return;
        }
        // Kept (and tried again next sync) while Cloudflare won't delete it;
        // the zone load balancer takes precedence over it meanwhile.
        if ($row->created_record && $row->record_id !== null
            && ! $this->deleted(fn () => $client->delete('zones/'.rawurlencode($row->zone_id).'/dns_records/'.rawurlencode($row->record_id)))) {
            return;
        }
        $row->delete();
    }

    /**
     * Runs a deletion, where "not found" means it's gone already. Any other
     * failure (permission, rate limit, outage) is thrown on: the resource
     * may still exist, so its ID must be kept.
     */
    private function ignoreMissing(callable $work): void
    {
        try {
            $work();
        } catch (IntegrationFailed $e) {
            if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                throw $e;
            }
        }
    }

    /** Deletes, and says whether it's gone (false: still there, kept for later). */
    private function deleted(callable $work): bool
    {
        try {
            $this->ignoreMissing($work);

            return true;
        } catch (IntegrationFailed $e) {
            report($e);

            return false;
        }
    }

    /**
     * Saves what a sync made as soon as it's made, so a failure later in
     * the same sync never loses a billed resource's ID.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $config
     */
    private function persist(AppLoadBalancer $lb, array $values, array $config = []): void
    {
        $lb->forceFill([...$values, 'config' => [...($lb->config ?? []), ...$config]]);
        if ($lb->exists) {
            $lb->save();
        }
    }

    private function client(Integration $integration): CloudflareClient
    {
        $provider = app(IntegrationProviders::class)->get(CloudflareDns::PROVIDER);
        assert($provider instanceof CloudflareProvider);

        return $provider->client($integration);
    }
}
