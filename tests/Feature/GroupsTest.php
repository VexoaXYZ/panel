<?php

use App\Models\Machine;
use App\Models\ServiceGroup;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function groupsHost(Workspace $workspace): string
{
    return $workspace->url();
}

test('services can be grouped, and a service sits in one group at most', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $base = groupsHost($workspace).'/machines/'.$machine->id.'/service-groups';
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($base, ['name' => ' Web ', 'services' => ['docker:aaa', 'docker:bbb']])->assertRedirect();
    $this->actingAs($owner)->post($base, ['name' => 'Data', 'services' => ['docker:bbb', 'docker:ccc']])->assertRedirect();

    $web = ServiceGroup::query()->where('name', 'Web')->sole();
    $data = ServiceGroup::query()->where('name', 'Data')->sole();
    expect($web->services)->toBe(['docker:aaa'])
        ->and($data->services)->toBe(['docker:bbb', 'docker:ccc']);

    $this->actingAs($owner)->put($base.'/'.$web->id, ['name' => 'Frontend', 'services' => ['docker:aaa', 'docker:ddd']])->assertRedirect();
    expect($web->fresh()->name)->toBe('Frontend');

    $this->actingAs($owner)->get(groupsHost($workspace).'/machines/'.$machine->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('serviceGroups', [
                ['id' => $data->id, 'name' => 'Data', 'services' => ['docker:bbb', 'docker:ccc'], 'iconUrl' => null],
                ['id' => $web->id, 'name' => 'Frontend', 'services' => ['docker:aaa', 'docker:ddd'], 'iconUrl' => null],
            ]));

    $this->actingAs($owner)->delete($base.'/'.$data->id)->assertRedirect();
    expect(ServiceGroup::query()->count())->toBe(1);
});

test('machines can be tagged and moved between tags', function () {
    $workspace = Workspace::factory()->create();
    [$a, $b, $c] = Machine::factory()->count(3)->for($workspace)->create();
    $owner = $workspace->owner;
    $base = groupsHost($workspace).'/tags';

    $this->actingAs($owner)->post($base.'/assign', ['type' => 'machine', 'ids' => [$a->id, $b->id], 'add' => ['EU']])->assertRedirect();
    $eu = Tag::query()->sole();
    expect($a->fresh()->tagIds())->toBe([$eu->id])
        ->and($c->fresh()->tagIds())->toBe([]);

    $this->actingAs($owner)->patch($base.'/'.$eu->id, ['name' => 'Europe'])->assertRedirect();
    $this->actingAs($owner)->post($base.'/assign', ['type' => 'machine', 'ids' => [$a->id], 'remove' => [$eu->id]])->assertRedirect();
    $this->actingAs($owner)->post($base.'/assign', ['type' => 'machine', 'ids' => [$c->id], 'add' => [$eu->id]])->assertRedirect();
    expect($a->fresh()->tagIds())->toBe([])
        ->and($c->fresh()->tagIds())->toBe([$eu->id]);

    $this->actingAs($owner)->get(groupsHost($workspace).'/machines')
        ->assertInertia(fn (Assert $page) => $page
            ->where('tags', [['id' => $eu->id, 'name' => 'Europe', 'color' => $eu->color, 'description' => null, 'scope' => null]])
            ->where('machines', function ($machines) use ($a, $b, $c) {
                $tags = collect($machines)->mapWithKeys(fn ($m) => [$m['id'] => collect($m['tags'])->pluck('name')->all()])->sortKeys()->all();

                return $tags === collect([$a->id => [], $b->id => ['Europe'], $c->id => ['Europe']])->sortKeys()->all();
            }));

    $this->actingAs($owner)->delete($base.'/'.$eu->id)->assertRedirect();
    expect($b->fresh())->not->toBeNull()
        ->and($b->fresh()->tagIds())->toBe([]);
});

test('tags stay inside their workspace and viewers cannot change them', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $other = Machine::factory()->create();
    $owner = $workspace->owner;

    $this->actingAs($owner)->post(groupsHost($workspace).'/tags/assign', ['type' => 'machine', 'ids' => [$other->id], 'add' => ['X']])
        ->assertNotFound();

    $foreign = Tag::query()->forceCreate(['workspace_id' => $other->workspace_id, 'name' => 'Theirs', 'key' => 'theirs']);
    $this->actingAs($owner)->delete(groupsHost($workspace).'/tags/'.$foreign->id)->assertNotFound();

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->post(groupsHost($workspace).'/machines/'.$machine->id.'/service-groups', ['name' => 'X', 'services' => []])
        ->assertForbidden();
    $this->actingAs($viewer)->post(groupsHost($workspace).'/tags', ['name' => 'X'])->assertForbidden();
});

test('a group can have an icon, removed with it', function () {
    Storage::fake('public');
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $base = groupsHost($workspace).'/machines/'.$machine->id.'/service-groups';

    $this->actingAs($workspace->owner)->post($base, ['name' => 'Cache', 'services' => ['app:shop', 'docker:bbb']])->assertRedirect();
    $group = ServiceGroup::query()->sole();

    $this->actingAs($workspace->owner)->post("{$base}/{$group->id}/icon", ['icon' => UploadedFile::fake()->image('c.png', 32, 32)])->assertRedirect();
    $path = $group->fresh()->icon_path;
    Storage::disk('public')->assertExists($path);
    expect($group->fresh()->toPageProps()['iconUrl'])->not->toBeNull()
        ->and($group->fresh()->services)->toBe(['app:shop', 'docker:bbb']);

    $this->actingAs($workspace->owner)->delete("{$base}/{$group->id}")->assertRedirect();
    Storage::disk('public')->assertMissing($path);
});
