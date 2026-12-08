<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;
use App\Models\Machine;
use App\Models\User;

/**
 * Default load balancing: the app's own machine keeps its domains and proxy
 * and distributes requests to copies on other machines over the project's
 * WireGuard network. Zero extra setup; adds capacity, not entry failover.
 */
final class EntryProxyDriver extends LoadBalancerDriver
{
    public const string KEY = 'entry_proxy';

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return self::t('Entry machine proxy');
    }

    public function description(): string
    {
        return self::t('Traffic enters through the app’s own machine and fans out to copies over the project’s private network.');
    }

    public function available(Machine $entry, string $app): array
    {
        return [
            'usable' => true,
            'reason' => null,
            'details' => [
                'entry' => $entry->name,
                'address' => $entry->ip_address,
            ],
        ];
    }

    public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult
    {
        return new LoadBalancerSyncResult(
            state: AppLoadBalancer::ACTIVE,
            mode: self::KEY,
            address: $entry->ip_address !== '' ? $entry->ip_address : null,
        );
    }
}
