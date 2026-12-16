<?php

namespace App\Support\Extensions;

use App\Enums\Currency;
use App\Models\Workspace;

interface Billing
{
    public function isBilled(Workspace $workspace): bool;

    public function currency(Workspace $workspace): ?Currency;

    /**
     * `planLabel` names what a workspace with no plan is on, where there is such a thing.
     *
     * @return array{subscriptionStatus: string|null, hasBillingPortal: bool, contract: array{key: string, label: string, machines: int, included: int, extra: int, price: int, extraPrice: int, interval: string}|null, planLabel?: string}
     */
    public function summary(Workspace $workspace): array;
}
