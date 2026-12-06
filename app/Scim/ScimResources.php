<?php

namespace App\Scim;

use App\Models\Workspace;
use App\Scim\Models\ScimGroup;
use App\Scim\Models\ScimUser;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

final class ScimResources
{
    private const array SERVER_OWNED = ['id', 'meta', 'schemas', 'groups', 'userName', 'externalId', 'active', 'password'];

    /** @return array<string, mixed> */
    public static function user(ScimUser $scim): array
    {
        $workspace = $scim->workspace;
        $stored = $scim->resource ?? [];
        foreach (self::SERVER_OWNED as $name) {
            if (($key = ScimFilter::key($stored, $name)) !== null) {
                unset($stored[$key]);
            }
        }

        $schemas = [Scim::USER];
        foreach ($stored as $name => $value) {
            if (str_starts_with(strtolower($name), 'urn:') && is_array($value)) {
                $schemas[] = $name;
            }
        }

        $resource = ['schemas' => $schemas, 'id' => $scim->uuid];
        if ($scim->external_id !== null) {
            $resource['externalId'] = $scim->external_id;
        }
        $resource['userName'] = $scim->user_name;
        $resource += $stored;
        $resource['active'] = $scim->active;
        $resource['groups'] = $scim->groups()->orderBy('display_name')->get()->map(fn (ScimGroup $group) => [
            'value' => $group->uuid,
            'display' => $group->display_name,
            '$ref' => Scim::baseUrl($workspace).'/Groups/'.$group->uuid,
            'type' => 'direct',
        ])->values()->all();
        $resource['meta'] = self::meta($workspace, 'User', $scim->uuid, $scim->created_at, $scim->updated_at);

        return $resource;
    }

    /** @return array<string, mixed> */
    public static function group(ScimGroup $group, bool $members = true): array
    {
        $workspace = $group->workspace;
        $resource = ['schemas' => [Scim::GROUP], 'id' => $group->uuid];
        if ($group->external_id !== null) {
            $resource['externalId'] = $group->external_id;
        }
        $resource['displayName'] = $group->display_name;
        if ($members) {
            $resource['members'] = $group->members()->orderBy('user_name')->get()->map(fn (ScimUser $member) => [
                'value' => $member->uuid,
                'display' => $member->user_name,
                '$ref' => Scim::baseUrl($workspace).'/Users/'.$member->uuid,
                'type' => 'User',
            ])->values()->all();
        }
        $resource['meta'] = self::meta($workspace, 'Group', $group->uuid, $group->created_at, $group->updated_at);

        return $resource;
    }

    /**
     * @return array<string, string|null>
     */
    private static function meta(Workspace $workspace, string $type, string $id, ?CarbonInterface $created, ?CarbonInterface $updated): array
    {
        return [
            'resourceType' => $type,
            'created' => $created?->toIso8601String(),
            'lastModified' => ($updated ?? $created)?->toIso8601String(),
            'location' => Scim::baseUrl($workspace).'/'.$type.'s/'.$id,
            'version' => 'W/"'.substr(sha1($id.'|'.($updated ?? $created)?->format('Y-m-d H:i:s.u')), 0, 16).'"',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $resources
     * @return array<string, mixed>
     */
    public static function list(array $resources, int $total, int $startIndex): array
    {
        return [
            'schemas' => [Scim::LIST],
            'totalResults' => $total,
            'itemsPerPage' => count($resources),
            'startIndex' => $startIndex,
            'Resources' => array_values($resources),
        ];
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    public static function select(array $resource, Request $request): array
    {
        $only = self::paths($request->query('attributes'));
        if ($only !== []) {
            $out = [];
            foreach ($resource as $key => $value) {
                $name = strtolower($key);
                if (in_array($name, ['id', 'schemas'], true)) {
                    $out[$key] = $value;
                } elseif (array_key_exists($name, $only)) {
                    $out[$key] = $only[$name] === [] || ! is_array($value) ? $value : self::keep($value, $only[$name], true);
                }
            }

            return $out;
        }

        foreach (self::paths($request->query('excludedAttributes')) as $name => $subs) {
            $key = ScimFilter::key($resource, $name);
            if ($key === null || in_array($name, ['id', 'schemas'], true)) {
                continue;
            }
            if ($subs === [] || ! is_array($resource[$key])) {
                unset($resource[$key]);
            } else {
                $resource[$key] = self::keep($resource[$key], $subs, false);
            }
        }

        return $resource;
    }

    /** @return array<string, list<string>> */
    private static function paths(mixed $list): array
    {
        $paths = [];
        foreach (explode(',', is_string($list) ? $list : '') as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $sub = null;
            if (str_starts_with(strtolower($name), 'urn:')) {
                $colon = (int) strrpos($name, ':');
                $last = substr($name, $colon + 1);
                $schema = substr($name, 0, $colon);
                if (in_array(strtolower($last), ['user', 'group'], true)) {
                    $top = $name;
                } elseif (ScimPath::isCore($schema)) {
                    [$top, $sub] = array_pad(explode('.', $last, 2), 2, null);
                } else {
                    [$top, $sub] = [$schema, $last];
                }
            } else {
                [$top, $sub] = array_pad(explode('.', $name, 2), 2, null);
            }
            $top = strtolower((string) $top);
            if ($sub === null || (array_key_exists($top, $paths) && $paths[$top] === [])) {
                $paths[$top] = [];
            } else {
                $paths[$top] = [...($paths[$top] ?? []), strtolower(explode('.', $sub)[0])];
            }
        }

        return $paths;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $subs
     * @return array<array-key, mixed>
     */
    private static function keep(array $value, array $subs, bool $only): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($item) => is_array($item) ? self::keep($item, $subs, $only) : $item, $value);
        }

        return array_filter($value, fn ($v, $k) => in_array(strtolower((string) $k), $subs, true) === $only, ARRAY_FILTER_USE_BOTH);
    }
}
