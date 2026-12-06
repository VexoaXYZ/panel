<?php

namespace App\Support\Machines;

/**
 * An inventory report as the daemon's protocol says it is, whatever the
 * machine sent. A machine is its owner's, so its report is theirs to
 * write: text where a list belongs, or a list where text does, must never
 * reach the code that reads inventories, least of all the jobs that go
 * through every workspace's machines in one run.
 */
final class InventoryShape
{
    private const int MAX_SERVICES = 5000;

    private const int MAX_ROWS = 5000;

    private const int MAX_DETAILS = 200;

    private const array SERVICE_LISTS = ['config_paths', 'capabilities'];

    private const array SERVICE_TEXT = ['key', 'name', 'kind', 'manager', 'status', 'version', 'working_dir', 'user', 'exec', 'data_dir', 'origin'];

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>|null null when it isn't an inventory at all
     */
    public static function clean(array $payload): ?array
    {
        if (! is_array($payload['services'] ?? null) || ! is_array($payload['listeners'] ?? null)) {
            return null;
        }

        $services = [];
        foreach (array_slice($payload['services'], 0, self::MAX_SERVICES) as $service) {
            if (is_array($service) && ($service = self::service($service)) !== null) {
                $services[] = $service;
            }
        }

        $clean = [];
        foreach (['scanned_at', 'duration_ms'] as $number) {
            if (is_numeric($payload[$number] ?? null)) {
                $clean[$number] = max(0, (int) $payload[$number]);
            }
        }
        $clean += [
            'complete' => ($payload['complete'] ?? false) === true,
            'services' => $services,
            'listeners' => self::rows($payload['listeners'], ['port', 'pid']),
        ];
        foreach (['certificates' => ['not_after'], 'scheduled' => [], 'unknown' => ['port', 'pid']] as $field => $numbers) {
            if (array_key_exists($field, $payload)) {
                $clean[$field] = self::rows($payload[$field], $numbers, $field === 'certificates' ? ['names'] : []);
            }
        }
        if (array_key_exists('warnings', $payload)) {
            $clean['warnings'] = self::texts($payload['warnings']);
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $service
     * @return array<string, mixed>|null
     */
    private static function service(array $service): ?array
    {
        if (! is_string($service['key'] ?? null) || $service['key'] === '' || ! is_string($service['name'] ?? null)) {
            return null;
        }

        $clean = [];
        foreach ($service as $field => $value) {
            $field = (string) $field;
            $clean[$field] = match (true) {
                in_array($field, self::SERVICE_TEXT, true) => is_string($value) ? $value : null,
                $field === 'ports' => self::numbers($value),
                in_array($field, self::SERVICE_LISTS, true) => self::texts($value),
                $field === 'details' => self::details($value),
                $field === 'confidence' => is_numeric($value) ? (int) $value : 0,
                is_array($value) => self::texts($value),
                is_scalar($value) => $value,
                default => null,
            };
        }
        $clean['ports'] ??= [];
        $clean['details'] ??= [];

        return $clean;
    }

    /**
     * Text by name, as the protocol has it. A number or a yes/no becomes
     * text; anything else isn't a detail.
     *
     * @return array<string, string>
     */
    private static function details(mixed $details): array
    {
        $clean = [];
        foreach (is_array($details) ? array_slice($details, 0, self::MAX_DETAILS, true) : [] as $name => $value) {
            if (is_string($value)) {
                $clean[(string) $name] = $value;
            } elseif (is_int($value) || is_float($value)) {
                $clean[(string) $name] = (string) $value;
            } elseif (is_bool($value)) {
                $clean[(string) $name] = $value ? 'true' : 'false';
            }
        }

        return $clean;
    }

    /**
     * Rows of plain fields: text, numbers, yes/no or nothing, and a list of
     * text only where the protocol has one.
     *
     * @param  list<string>  $numbers  fields that are whole numbers
     * @param  list<string>  $lists  fields that are lists of text
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows, array $numbers, array $lists = []): array
    {
        $clean = [];
        foreach (is_array($rows) ? array_slice($rows, 0, self::MAX_ROWS) : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kept = [];
            foreach ($row as $field => $value) {
                $field = (string) $field;
                $kept[$field] = match (true) {
                    in_array($field, $numbers, true) => is_numeric($value) ? (int) $value : null,
                    in_array($field, $lists, true) => self::texts($value),
                    is_scalar($value) => $value,
                    default => null,
                };
            }
            $clean[] = $kept;
        }

        return $clean;
    }

    /** @return list<string> */
    private static function texts(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], 'is_string'));
    }

    /** @return list<int> */
    private static function numbers(mixed $values): array
    {
        return array_values(array_map('intval', array_filter(is_array($values) ? $values : [], 'is_numeric')));
    }
}
