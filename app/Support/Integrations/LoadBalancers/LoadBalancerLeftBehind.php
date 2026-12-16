<?php

namespace App\Support\Integrations\LoadBalancers;

use App\Support\Integrations\IntegrationFailed;
use RuntimeException;

/**
 * Creating a load balancer failed part way, and what it had made couldn't be
 * undone either: `$left` names what still exists at the provider, so the
 * panel keeps it and deletes it later instead of forgetting a billed
 * resource.
 */
final class LoadBalancerLeftBehind extends RuntimeException
{
    public function __construct(public readonly IntegrationFailed $failure, public readonly ProvisionedLoadBalancer $left)
    {
        parent::__construct($failure->getMessage(), 0, $failure);
    }
}
