<?php

namespace App\Support\Machines;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\DaemonFacts;

final class MachineMetadata
{
    /** @var list<string> */
    public const BUILT_IN = ['provider', 'region', 'tier'];

    public const MAX_VALUE = 100;

    public static function value(Machine $machine, string $field): ?string
    {
        $value = match ($field) {
            'provider' => $machine->provider,
            'region' => $machine->region,
            'tier' => $machine->tier,
            default => null,
        };

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** provider, region and tier match by value (any case); tag matches a machine carrying that tag (by id). */
    public static function validField(string $field): bool
    {
        return in_array($field, [...self::BUILT_IN, 'tag'], true);
    }

    public static function matches(Machine $machine, string $field, string $value): bool
    {
        if ($field === 'tag') {
            return ctype_digit(trim($value)) && $machine->hasTag((int) $value);
        }
        $mine = self::value($machine, $field);

        return $mine !== null && mb_strtolower($mine) === mb_strtolower(trim($value));
    }

    /**
     * @param  array{provider?: string|null, region?: string|null, tier?: string|null}  $changes
     * @return list<string>
     */
    public static function apply(Machine $machine, array $changes): array
    {
        $before = ['provider' => $machine->provider, 'region' => $machine->region, 'tier' => $machine->tier];

        if (array_key_exists('provider', $changes)) {
            $provider = trim((string) $changes['provider']);
            $machine->forceFill($provider === ''
                ? ['provider_manual' => false, 'provider' => DaemonFacts::provider($machine->facts ?? []) ?? 'Other']
                : ['provider_manual' => true, 'provider' => mb_substr($provider, 0, 60)]);
        }
        if (array_key_exists('region', $changes)) {
            $region = trim((string) $changes['region']);
            $machine->forceFill($region === ''
                ? ['region_manual' => false, 'region' => self::detectedRegion($machine)]
                : ['region_manual' => true, 'region' => mb_substr($region, 0, 60)]);
        }
        if (array_key_exists('tier', $changes)) {
            $tier = trim((string) $changes['tier']);
            $machine->forceFill(['tier' => $tier === '' ? null : mb_substr($tier, 0, 60)]);
        }

        $after = ['provider' => $machine->provider, 'region' => $machine->region, 'tier' => $machine->tier];

        return array_keys(array_filter($after, fn ($value, $field) => $value !== $before[$field], ARRAY_FILTER_USE_BOTH));
    }

    /** @param  array<string, mixed>|null  $facts */
    public static function detectedRegion(Machine $machine, ?array $facts = null): ?string
    {
        $region = ($facts ?? $machine->facts ?? [])['hosting']['region'] ?? null;

        return is_string($region) && $region !== '' ? mb_substr($region, 0, 60) : null;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, string|null>
     */
    public static function fromFacts(Machine $machine, array $facts, ?string $provider): array
    {
        $changes = [];
        if (! $machine->provider_manual) {
            $changes['provider'] = $provider ?? $machine->provider;
        }
        if (! $machine->region_manual && ($region = self::detectedRegion($machine, $facts)) !== null) {
            $changes['region'] = $region;
        }

        return $changes;
    }

    /** @return array{providers: list<string>, regions: list<string>, tiers: list<string>} */
    public static function inUse(Workspace $workspace): array
    {
        $machines = $workspace->machines()->get(['provider', 'region', 'tier']);
        $distinct = fn (string $field) => array_values($machines->pluck($field)->filter(fn ($v) => is_string($v) && $v !== '')->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->all());

        return [
            'providers' => $distinct('provider'),
            'regions' => $distinct('region'),
            'tiers' => $distinct('tier'),
        ];
    }
}
