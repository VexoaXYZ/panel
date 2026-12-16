<?php

namespace App\Scim;

use App\Models\Activity;
use App\Models\Workspace;
use App\Scim\Models\ScimGroup;
use App\Scim\Models\ScimUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ScimGroups
{
    /**
     * @param  array<string, mixed>  $body
     */
    public static function create(Workspace $workspace, array $body): ScimGroup
    {
        $name = self::displayName($body);
        if (ScimGroup::forWorkspace($workspace)->where('display_name_key', ScimGroup::key($name))->exists()) {
            throw ScimException::uniqueness("A group called {$name} is already provisioned in {$workspace->name}.");
        }
        $members = self::memberIds($workspace, ScimFilter::get($body, 'members') ?? []);

        return DB::transaction(function () use ($workspace, $body, $name, $members): ScimGroup {
            $group = ScimGroup::forWorkspace($workspace)->create([
                'display_name' => $name,
                'external_id' => self::externalId($body),
            ]);
            $group->setRelation('workspace', $workspace);
            Activity::system($workspace, 'scim.group_create', $name, meta: array_filter(['members' => count($members) ?: null]));
            self::sync($group, $members, false);

            return $group;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function replace(ScimGroup $group, array $body): ScimGroup
    {
        $members = ScimFilter::key($body, 'members') !== null
            ? self::memberIds($group->workspace, ScimFilter::get($body, 'members') ?? [])
            : null;

        return self::update($group, self::displayName($body), self::externalId($body), $members);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function patch(ScimGroup $group, array $body): ScimGroup
    {
        $current = array_filter([
            'displayName' => $group->display_name,
            'externalId' => $group->external_id,
        ], fn ($v) => $v !== null);
        $current['members'] = $group->members()->pluck('uuid')->map(fn (string $id) => ['value' => $id])->all();

        $patched = ScimPatch::apply($current, $body, ['displayName']);
        $members = ScimFilter::get($patched, 'members');

        return self::update(
            $group,
            self::displayName($patched),
            self::externalId($patched),
            self::memberIds($group->workspace, is_array($members) ? $members : []),
        );
    }

    public static function delete(ScimGroup $group): void
    {
        DB::transaction(function () use ($group): void {
            $former = $group->members()->get();
            $group->members()->detach();
            $group->delete();
            Activity::system($group->workspace, 'scim.group_delete', $group->display_name, meta: array_filter(['members' => $former->count() ?: null]));
            self::recompute($group->workspace, $former->all());
        });
    }

    /** @param  list<int>|null  $members */
    private static function update(ScimGroup $group, string $name, ?string $externalId, ?array $members): ScimGroup
    {
        $workspace = $group->workspace;
        if (ScimGroup::key($name) !== $group->display_name_key
            && ScimGroup::forWorkspace($workspace)->where('display_name_key', ScimGroup::key($name))->whereKeyNot($group->id)->exists()) {
            throw ScimException::uniqueness("Another group here is already called {$name}.");
        }

        return DB::transaction(function () use ($group, $name, $externalId, $members): ScimGroup {
            $from = $group->display_name;
            $group->fill(['display_name' => $name, 'external_id' => $externalId]);
            $renamed = $group->isDirty('display_name');
            $group->save();
            if ($renamed) {
                Activity::system($group->workspace, 'scim.group_rename', $name, meta: ['from' => $from]);
                self::recompute($group->workspace, $group->members()->get()->all());
            }
            if ($members !== null) {
                self::sync($group, $members, true);
            }

            return $group;
        });
    }

    /** @param  list<int>  $members */
    private static function sync(ScimGroup $group, array $members, bool $record): void
    {
        $current = $group->members()->pluck('scim_users.id')->map(fn ($id) => (int) $id)->all();
        $added = array_values(array_diff($members, $current));
        $removed = array_values(array_diff($current, $members));
        if ($added === [] && $removed === []) {
            return;
        }

        if ($removed !== []) {
            $group->members()->detach($removed);
        }
        if ($added !== []) {
            $group->members()->attach(array_fill_keys($added, ['created_at' => now()]));
        }
        $group->touch();

        if ($record) {
            $names = fn (array $ids) => ScimUser::query()->whereKey($ids)->orderBy('user_name')->limit(5)->pluck('user_name')->all();
            Activity::system($group->workspace, 'scim.group_members', $group->display_name, meta: array_filter([
                'added' => count($added) ?: null,
                'removed' => count($removed) ?: null,
                'added_names' => $names($added) ?: null,
                'removed_names' => $names($removed) ?: null,
            ]));
        }

        self::recompute($group->workspace, ScimUser::query()->whereKey([...$added, ...$removed])->get()->all());
    }

    /**
     * @param  array<int, ScimUser>  $users
     */
    private static function recompute(Workspace $workspace, array $users): void
    {
        foreach ($users as $scim) {
            $scim->setRelation('workspace', $workspace);
            ScimMembership::recompute($scim);
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function displayName(array $body): string
    {
        $name = ScimFilter::get($body, 'displayName');
        if (! is_scalar($name) || trim((string) $name) === '') {
            throw ScimException::invalidValue('displayName is required.');
        }
        $name = trim((string) $name);
        if (mb_strlen($name) > 255) {
            throw ScimException::invalidValue('displayName is longer than 255 characters.');
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function externalId(array $body): ?string
    {
        $id = ScimFilter::get($body, 'externalId');

        return is_scalar($id) && trim((string) $id) !== '' ? mb_substr(trim((string) $id), 0, 255) : null;
    }

    /** @return list<int> */
    private static function memberIds(Workspace $workspace, mixed $members): array
    {
        if (! is_array($members)) {
            throw ScimException::invalidValue('members has to be a list.');
        }
        $wanted = [];
        foreach (array_is_list($members) ? $members : [$members] as $member) {
            $value = is_array($member) ? ScimFilter::get($member, 'value') : $member;
            if (! is_string($value) || trim($value) === '') {
                throw ScimException::invalidValue('Each member needs a value: the id of a user provisioned here.');
            }
            $wanted[] = mb_strtolower(trim($value));
        }
        $wanted = array_values(array_unique($wanted));
        if ($wanted === []) {
            return [];
        }

        $valid = array_values(array_filter($wanted, fn (string $id) => Str::isUuid($id)));
        $found = $valid === [] ? collect() : ScimUser::forWorkspace($workspace)->whereIn('uuid', $valid)->pluck('id', 'uuid');
        $missing = array_values(array_diff($wanted, $found->keys()->all()));
        if ($missing !== []) {
            throw ScimException::invalidValue('No user here has the id '.$missing[0].'. Provision people before adding them to groups.');
        }

        return array_values($found->map(fn ($id) => (int) $id)->all());
    }
}
