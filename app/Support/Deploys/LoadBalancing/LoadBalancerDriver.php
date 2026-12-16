<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;
use App\Models\Machine;
use App\Models\User;

/**
 * Contract for any load balancing strategy (built-in or added by a package
 * through Extensions::addLoadBalancerDriver(), such as a partner native LB).
 */
abstract class LoadBalancerDriver
{
    /** Stable key kept in machines.app_settings[<app>].scaling.lb.driver. */
    abstract public function key(): string;

    /** Short name shown in the Scaling tab. */
    abstract public function name(): string;

    /** Plain, short description shown under the picker. */
    abstract public function description(): string;

    /**
     * Whether this driver can be used for the app right now, why not when it
     * can't, and any extra metadata the UI needs (e.g., detected Cloudflare
     * mode, eligible edge nodes, or connected cloud LB accounts).
     *
     * @return array{usable: bool, reason: string|null, details: array<string, mixed>}
     */
    abstract public function available(Machine $entry, string $app): array;

    /**
     * Whether secondary machines must also serve the app's domains directly
     * via their own reverse proxy (multi-entry) instead of `elsewhere: true`.
     */
    public function needsMultiEntry(): bool
    {
        return false;
    }

    /**
     * Reconciles the load balancer with the app's current live origins.
     *
     * @param  list<LoadBalancerOrigin>  $origins
     */
    abstract public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult;

    /**
     * Tears down any external resources ServerOS created for this app when
     * scaling turns off, the driver changes, or the app is removed.
     */
    public function remove(AppLoadBalancer $lb, Machine $entry, string $app, ?User $user = null): void {}

    /**
     * Extra read-only props shown on the Scaling tab (e.g., copyable HAProxy
     * or nginx snippets, Cloudflare mode/TLS state, or cloud LB endpoint).
     *
     * @param  list<LoadBalancerOrigin>  $origins
     * @return array<string, mixed>
     */
    public function props(AppLoadBalancer $lb, Machine $entry, string $app, array $origins): array
    {
        return [];
    }

    /** @param  array<string, string|int>  $replace */
    protected static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }
}
