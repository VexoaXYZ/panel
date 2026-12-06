<?php

use App\Enums\Plan;
use App\Enums\WorkspaceRole;
use App\Models\Activity;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceJoinRequest;
use App\Scim\Models\ScimGroup;
use App\Scim\Models\ScimUser;
use App\Scim\Models\WorkspaceScimToken;
use App\Scim\Scim;
use App\Scim\ScimRoles;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use App\Support\Activity\ActivityLine;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Workspaces\RoleChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

afterEach(function () {
    ScimRoles::fake(null);
});

function scimWorkspace(Plan $plan = Plan::Business, string $domain = 'acme.com'): Workspace
{
    $workspace = Workspace::factory()->onPlan($plan)->create();
    $workspace->emailDomains()->create(['domain' => $domain])->forceFill(['verified_at' => now()])->save();

    return $workspace;
}

function scimSecret(Workspace $workspace, string $name = 'Okta'): string
{
    return WorkspaceScimToken::issue($workspace, $workspace->owner, $name)[1];
}

/** @param  array<string, mixed>|null  $body */
function scimCall(string $method, string $url, ?string $secret, ?array $body = null): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/scim+json', 'HTTP_ACCEPT' => 'application/scim+json'];
    if ($secret !== null) {
        $server['HTTP_AUTHORIZATION'] = "Bearer {$secret}";
    }

    return test()->call($method, $url, [], [], [], $server, $body === null ? null : (string) json_encode($body));
}

function scimUrl(Workspace $workspace, string $path = ''): string
{
    return Scim::baseUrl($workspace).$path;
}

/** @return array<string, mixed> */
function oktaUser(string $email = 'ada@acme.com', string $given = 'Ada', string $family = 'Lovelace'): array
{
    return [
        'schemas' => [Scim::USER],
        'userName' => $email,
        'name' => ['givenName' => $given, 'familyName' => $family],
        'emails' => [['primary' => true, 'value' => $email, 'type' => 'work']],
        'displayName' => "{$given} {$family}",
        'locale' => 'en-US',
        'externalId' => '00u'.Str::random(10),
        'groups' => [],
        'password' => 'never-kept',
        'active' => true,
    ];
}

/** @return array<string, mixed> */
function scimPatch(array ...$operations): array
{
    return ['schemas' => [Scim::PATCH], 'Operations' => $operations];
}

function scimProvision(Workspace $workspace, string $secret, array $body): string
{
    return scimCall('POST', scimUrl($workspace, '/Users'), $secret, $body)->assertCreated()->json('id');
}

test('without a token, SCIM answers 401 as a SCIM error', function () {
    $workspace = scimWorkspace();

    $response = scimCall('GET', scimUrl($workspace, '/Users'), null)->assertUnauthorized();

    expect($response->headers->get('Content-Type'))->toStartWith('application/scim+json')
        ->and($response->headers->get('WWW-Authenticate'))->toContain('Bearer')
        ->and($response->json('schemas'))->toBe([Scim::ERROR])
        ->and($response->json('status'))->toBe('401');
});

test('a wrong, revoked or other workspace’s token is refused', function () {
    $workspace = scimWorkspace();
    $other = scimWorkspace(domain: 'other.com');
    [$revoked, $revokedSecret] = WorkspaceScimToken::issue($workspace, $workspace->owner, 'Old');
    $revoked->revoke();

    scimCall('GET', scimUrl($workspace, '/Users'), 'scim_nope')->assertUnauthorized();
    scimCall('GET', scimUrl($workspace, '/Users'), $revokedSecret)->assertUnauthorized();
    scimCall('GET', scimUrl($workspace, '/Users'), scimSecret($other))->assertUnauthorized();
    scimCall('GET', scimUrl($workspace, '/Users'), mcpKey($workspace))->assertUnauthorized();
});

test('SCIM is on every plan, and stops when the workspace has none', function () {
    $workspace = scimWorkspace(Plan::Essential);
    $secret = scimSecret($workspace);

    scimCall('GET', scimUrl($workspace, '/Users'), $secret)->assertOk();

    $workspace->forceFill(['plan' => null, 'trial_ends_at' => now()->subDay()])->save();
    scimCall('GET', scimUrl($workspace, '/Users'), $secret)
        ->assertForbidden()
        ->assertJsonPath('detail', fn (string $detail) => str_contains($detail, 'needs a plan'));
});

test('a token notes when it was last used', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);

    scimCall('GET', scimUrl($workspace, '/Users'), $secret)->assertOk();

    expect(WorkspaceScimToken::query()->sole()->last_used_at)->not->toBeNull();
});

test('an address sending wrong tokens is slowed down', function () {
    $workspace = scimWorkspace();
    foreach (range(1, 30) as $i) {
        scimCall('GET', scimUrl($workspace, '/Users'), 'scim_wrong')->assertUnauthorized();
    }

    scimCall('GET', scimUrl($workspace, '/Users'), scimSecret($workspace))->assertStatus(429);
});

test('SCIM lives on the main domain only', function () {
    $workspace = scimWorkspace();

    scimCall('GET', 'https://'.$workspace->host().'/scim/v2/'.$workspace->id.'/Users', scimSecret($workspace))->assertNotFound();
});

test('the service provider config says what’s supported', function () {
    $workspace = scimWorkspace();

    scimCall('GET', scimUrl($workspace, '/ServiceProviderConfig'), scimSecret($workspace))
        ->assertOk()
        ->assertJsonPath('schemas', [Scim::SERVICE_PROVIDER_CONFIG])
        ->assertJsonPath('patch.supported', true)
        ->assertJsonPath('bulk.supported', false)
        ->assertJsonPath('filter.supported', true)
        ->assertJsonPath('filter.maxResults', 200)
        ->assertJsonPath('changePassword.supported', false)
        ->assertJsonPath('sort.supported', false)
        ->assertJsonPath('authenticationSchemes.0.type', 'oauthbearertoken');
});

test('resource types and schemas are listed', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);

    scimCall('GET', scimUrl($workspace, '/ResourceTypes'), $secret)
        ->assertOk()
        ->assertJsonPath('schemas', [Scim::LIST])
        ->assertJsonPath('totalResults', 2)
        ->assertJsonPath('Resources.0.id', 'User')
        ->assertJsonPath('Resources.0.endpoint', '/Users')
        ->assertJsonPath('Resources.0.schemaExtensions.0.schema', Scim::ENTERPRISE_USER)
        ->assertJsonPath('Resources.1.id', 'Group');
    scimCall('GET', scimUrl($workspace, '/ResourceTypes/Group'), $secret)->assertOk()->assertJsonPath('schema', Scim::GROUP);
    scimCall('GET', scimUrl($workspace, '/ResourceTypes/Device'), $secret)->assertNotFound()->assertJsonPath('schemas', [Scim::ERROR]);

    $schemas = scimCall('GET', scimUrl($workspace, '/Schemas'), $secret)->assertOk();
    expect(collect($schemas->json('Resources'))->pluck('id')->all())->toBe([Scim::USER, Scim::GROUP, Scim::ENTERPRISE_USER])
        ->and(collect($schemas->json('Resources.0.attributes'))->firstWhere('name', 'userName'))->toMatchArray(['required' => true, 'uniqueness' => 'server']);
    scimCall('GET', scimUrl($workspace, '/Schemas/'.Scim::GROUP), $secret)->assertOk()->assertJsonPath('name', 'Group');
});

test('an unknown SCIM endpoint answers with a SCIM error, not a page', function () {
    $workspace = scimWorkspace();

    scimCall('GET', scimUrl($workspace, '/Devices'), scimSecret($workspace))
        ->assertNotFound()
        ->assertJsonPath('schemas', [Scim::ERROR]);
});

test('Okta’s flow: look up, create, deactivate, reactivate', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);

    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('userName eq "ada@acme.com"').'&startIndex=1&count=100'), $secret)
        ->assertOk()
        ->assertJsonPath('totalResults', 0)
        ->assertJsonPath('Resources', []);

    $created = scimCall('POST', scimUrl($workspace, '/Users'), $secret, oktaUser())
        ->assertCreated()
        ->assertJsonPath('userName', 'ada@acme.com')
        ->assertJsonPath('active', true)
        ->assertJsonPath('name.givenName', 'Ada')
        ->assertJsonPath('meta.resourceType', 'User');
    $id = $created->json('id');
    expect(Str::isUuid($id))->toBeTrue()
        ->and($created->headers->get('Location'))->toBe(scimUrl($workspace, "/Users/{$id}"))
        ->and($created->json('meta.location'))->toBe(scimUrl($workspace, "/Users/{$id}"))
        ->and($created->json())->not->toHaveKey('password');

    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    expect($ada->name)->toBe('Ada Lovelace')
        ->and($ada->email_verified_at)->not->toBeNull()
        ->and($ada->password_set_at)->toBeNull()
        ->and($workspace->roleOf($ada))->toBe(WorkspaceRole::Member)
        ->and($ada->workspaces()->count())->toBe(1)
        ->and(ScimUser::query()->sole()->created_user)->toBeTrue()
        ->and(json_encode(ScimUser::query()->sole()->resource))->not->toContain('never-kept');

    $join = Activity::query()->where('action', 'member.join')->sole();
    expect($join->meta)->toMatchArray(['via' => 'scim', 'client' => 'Okta', 'role' => 'Member'])
        ->and($join->source)->toBe('api')
        ->and(ActivityLine::sentence($join))->toBe('Okta (SCIM) added Ada Lovelace to the workspace as Member');

    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('userName eq "ADA@acme.com"')), $secret)
        ->assertJsonPath('totalResults', 1)
        ->assertJsonPath('Resources.0.id', $id);
    scimCall('GET', scimUrl($workspace, "/Users/{$id}"), $secret)->assertOk()->assertJsonPath('id', $id);

    DB::table('sessions')->insert(['id' => 'ada-session', 'user_id' => $ada->id, 'payload' => '', 'last_activity' => time()]);

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'replace', 'value' => ['active' => false]]))
        ->assertOk()
        ->assertJsonPath('active', false);

    expect($workspace->hasMember($ada))->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $ada->id)->exists())->toBeFalse()
        ->and($ada->fresh()->suspended_at)->toBeNull()
        ->and(WorkspaceJoinRequest::query()->where('user_id', $ada->id)->where('state', WorkspaceJoinRequest::DENIED)->exists())->toBeTrue();
    $removed = Activity::query()->where('action', 'member.remove')->sole();
    expect($removed->meta)->toMatchArray(['via' => 'scim', 'reason' => 'deactivated', 'signed_out' => true])
        ->and(ActivityLine::sentence($removed))->toBe('Okta (SCIM) removed Ada Lovelace from the workspace, deactivated in the identity provider, and signed them out');

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'replace', 'value' => ['active' => true]]))
        ->assertOk()
        ->assertJsonPath('active', true);
    expect($workspace->roleOf($ada))->toBe(WorkspaceRole::Member);
});

test('Google sign-in on the domain doesn’t bring back someone deprovisioned', function () {
    $workspace = scimWorkspace();
    $workspace->forceFill(['domain_join' => 'auto'])->save();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());
    $ada = User::query()->where('email', 'ada@acme.com')->sole();

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'replace', 'value' => ['active' => false]]))->assertOk();

    expect(app(GoogleTeamAccess::class)->join($ada, 'acme.com'))->toBeNull()
        ->and($workspace->hasMember($ada))->toBeFalse();
});

test('deactivating someone who’s in other workspaces leaves their sessions alone', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $grace = User::factory()->create(['email' => 'Grace@Acme.com', 'name' => 'Grace Hopper']);
    Workspace::factory()->create(['owner_id' => $grace->id]);
    DB::table('sessions')->insert(['id' => 'grace-session', 'user_id' => $grace->id, 'payload' => '', 'last_activity' => time()]);

    $id = scimProvision($workspace, $secret, oktaUser('grace@acme.com', 'Grace', 'Hopper'));
    $scim = ScimUser::query()->sole();
    expect($scim->user_id)->toBe($grace->id)
        ->and($scim->created_user)->toBeFalse()
        ->and(User::query()->count())->toBe(2);

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'replace', 'value' => ['active' => false]]))->assertOk();

    expect($workspace->hasMember($grace))->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $grace->id)->exists())->toBeTrue();
});

test('a pending invite for someone deprovisioned is cancelled', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());
    WorkspaceInvitation::query()->forceCreate([
        'workspace_id' => $workspace->id,
        'email' => 'ada@acme.com',
        'role' => 'member',
        'token' => Str::random(40),
        'invited_by' => $workspace->owner_id,
        'expires_at' => now()->addWeek(),
    ]);

    scimCall('DELETE', scimUrl($workspace, "/Users/{$id}"), $secret)->assertNoContent();

    expect($workspace->invitations()->count())->toBe(0);
});

test('Entra’s flow: look up by externalId, create, patch with paths and value objects, delete', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace, 'Entra ID');

    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('externalId eq "58342554-38d6-4ec8-948c-50044d0a33fd"')), $secret)
        ->assertOk()
        ->assertJsonPath('totalResults', 0);

    $created = scimCall('POST', scimUrl($workspace, '/Users'), $secret, [
        'schemas' => [Scim::USER, Scim::ENTERPRISE_USER],
        'externalId' => '58342554-38d6-4ec8-948c-50044d0a33fd',
        'userName' => 'Ada.Lovelace@acme.com',
        'active' => true,
        'displayName' => 'Ada Lovelace',
        'emails' => [['primary' => true, 'type' => 'work', 'value' => 'Ada.Lovelace@acme.com']],
        'meta' => ['resourceType' => 'User'],
        'name' => ['formatted' => 'Ada Lovelace', 'familyName' => 'Lovelace', 'givenName' => 'Ada'],
        'title' => 'Analyst',
        Scim::ENTERPRISE_USER => ['department' => 'Engines', 'employeeNumber' => '1815'],
    ])->assertCreated()
        ->assertJsonPath('schemas', [Scim::USER, Scim::ENTERPRISE_USER]);
    expect($created->json()[Scim::ENTERPRISE_USER])->toBe(['department' => 'Engines', 'employeeNumber' => '1815']);
    $id = $created->json('id');

    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('externalId eq "58342554-38d6-4ec8-948c-50044d0a33fd"')), $secret)
        ->assertJsonPath('totalResults', 1)
        ->assertJsonPath('Resources.0.id', $id);
    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('externalId eq "58342554-38D6-4EC8-948C-50044D0A33FD"')), $secret)
        ->assertJsonPath('totalResults', 0);

    $ada = User::query()->where('email', 'ada.lovelace@acme.com')->sole();

    $patched = scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(
        ['op' => 'Replace', 'path' => 'name.givenName', 'value' => 'Augusta'],
        ['op' => 'Replace', 'path' => 'displayName', 'value' => 'Augusta Lovelace'],
        ['op' => 'Replace', 'path' => 'emails[type eq "work"].value', 'value' => 'augusta@acme.com'],
        ['op' => 'Replace', 'path' => 'externalId', 'value' => 'new-external-id'],
        ['op' => 'Add', 'path' => 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User:costCenter', 'value' => 'R&D'],
        ['op' => 'Replace', 'path' => 'title', 'value' => 'Countess'],
    ))->assertOk()
        ->assertJsonPath('name.givenName', 'Augusta')
        ->assertJsonPath('displayName', 'Augusta Lovelace')
        ->assertJsonPath('emails.0.value', 'augusta@acme.com')
        ->assertJsonPath('externalId', 'new-external-id')
        ->assertJsonPath('title', 'Countess');
    expect($patched->json()[Scim::ENTERPRISE_USER])->toMatchArray(['costCenter' => 'R&D', 'department' => 'Engines']);

    $ada->refresh();
    expect($ada->name)->toBe('Augusta Lovelace')
        ->and($ada->email)->toBe('ada.lovelace@acme.com')
        ->and(Activity::query()->where('action', 'scim.email_kept')->sole()->meta)->toMatchArray(['email' => 'ada.lovelace@acme.com', 'sent' => 'augusta@acme.com']);

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(
        ['op' => 'Add', 'value' => ['name.familyName' => 'King', 'nickName' => 'Ada']],
        ['op' => 'Remove', 'path' => 'title'],
    ))->assertOk()
        ->assertJsonPath('name.familyName', 'King')
        ->assertJsonPath('nickName', 'Ada')
        ->assertJsonMissingPath('title');

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'Replace', 'path' => 'active', 'value' => 'False']))
        ->assertOk()
        ->assertJsonPath('active', false);
    expect($workspace->hasMember($ada))->toBeFalse();

    scimCall('DELETE', scimUrl($workspace, "/Users/{$id}"), $secret)->assertNoContent();
    scimCall('GET', scimUrl($workspace, "/Users/{$id}"), $secret)->assertNotFound()->assertJsonPath('schemas', [Scim::ERROR]);
    expect(ScimUser::query()->count())->toBe(0)
        ->and(User::query()->whereKey($ada->id)->exists())->toBeTrue()
        ->and(Activity::query()->where('action', 'scim.user_delete')->exists())->toBeTrue();
});

test('deleting an active user removes them from the workspace', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());

    scimCall('DELETE', scimUrl($workspace, "/Users/{$id}"), $secret)->assertNoContent();

    expect($workspace->members()->where('email', 'ada@acme.com')->exists())->toBeFalse()
        ->and(Activity::query()->where('action', 'member.remove')->sole()->meta['reason'])->toBe('deleted');
});

test('deprovisioning someone revokes their keys and app connections here', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());
    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    [$key] = McpToken::issueKey($workspace, $ada, 'Laptop', ['read'], McpToken::API);

    scimCall('DELETE', scimUrl($workspace, "/Users/{$id}"), $secret)->assertNoContent();

    expect($key->fresh()->revoked_at)->not->toBeNull();
});

test('a PUT replaces the user', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());

    scimCall('PUT', scimUrl($workspace, "/Users/{$id}"), $secret, [
        'schemas' => [Scim::USER],
        'id' => $id,
        'userName' => 'ada@acme.com',
        'name' => ['givenName' => 'Ada', 'familyName' => 'Byron'],
        'emails' => [['value' => 'ada@acme.com', 'type' => 'work', 'primary' => true]],
        'active' => true,
    ])->assertOk()
        ->assertJsonPath('name.familyName', 'Byron')
        ->assertJsonMissingPath('locale');

    expect(User::query()->where('email', 'ada@acme.com')->sole()->name)->toBe('Ada Byron');
});

test('a userName that’s taken here is a 409', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    scimProvision($workspace, $secret, oktaUser());

    scimCall('POST', scimUrl($workspace, '/Users'), $secret, oktaUser('ADA@ACME.COM'))
        ->assertStatus(409)
        ->assertJsonPath('scimType', 'uniqueness')
        ->assertJsonPath('status', '409');

    $other = scimProvision($workspace, $secret, oktaUser('grace@acme.com', 'Grace', 'Hopper'));
    scimCall('PATCH', scimUrl($workspace, "/Users/{$other}"), $secret, scimPatch(['op' => 'replace', 'path' => 'userName', 'value' => 'ada@acme.com']))
        ->assertStatus(409);
});

test('people on a domain the workspace hasn’t verified can’t be added', function () {
    $workspace = scimWorkspace();
    $workspace->emailDomains()->create(['domain' => 'pending.com']);

    scimCall('POST', scimUrl($workspace, '/Users'), scimSecret($workspace), oktaUser('ada@pending.com'))
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidValue')
        ->assertJsonPath('detail', fn (string $detail) => str_contains($detail, 'ada@pending.com') && str_contains($detail, 'acme.com'));

    expect(User::query()->where('email', 'ada@pending.com')->exists())->toBeFalse()
        ->and(ScimUser::query()->count())->toBe(0);
});

test('without a verified domain, SCIM says to verify one', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();

    scimCall('POST', scimUrl($workspace, '/Users'), scimSecret($workspace), oktaUser())
        ->assertStatus(400)
        ->assertJsonPath('detail', fn (string $detail) => str_contains($detail, 'verified an email domain yet'));
});

test('someone already a member can be provisioned from any domain, and keeps their role', function () {
    $workspace = scimWorkspace();
    $contractor = User::factory()->create(['email' => 'sam@contractor.io']);
    $workspace->members()->attach($contractor->id, ['role' => 'admin']);

    scimProvision($workspace, scimSecret($workspace), oktaUser('sam@contractor.io', 'Sam', 'Carter'));

    expect($workspace->roleOf($contractor))->toBe(WorkspaceRole::Admin)
        ->and($contractor->fresh()->name)->not->toBe('Sam Carter')
        ->and(Activity::query()->where('action', 'scim.user_link')->exists())->toBeTrue()
        ->and(Activity::query()->where('action', 'member.join')->exists())->toBeFalse();
});

test('a user needs a userName and an email', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);

    scimCall('POST', scimUrl($workspace, '/Users'), $secret, ['schemas' => [Scim::USER], 'name' => ['givenName' => 'Ada']])
        ->assertStatus(400)
        ->assertJsonPath('detail', 'userName is required.');
    scimCall('POST', scimUrl($workspace, '/Users'), $secret, ['schemas' => [Scim::USER], 'userName' => 'ada'])
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidValue');
});

test('the owner is never deprovisioned', function () {
    $workspace = scimWorkspace();
    $owner = $workspace->owner;
    $owner->forceFill(['email' => 'boss@acme.com'])->save();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser('boss@acme.com', 'The', 'Boss'));

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'replace', 'value' => ['active' => false]]))
        ->assertForbidden()
        ->assertJsonPath('schemas', [Scim::ERROR]);
    scimCall('DELETE', scimUrl($workspace, "/Users/{$id}"), $secret)->assertForbidden();

    expect($workspace->roleOf($owner))->toBe(WorkspaceRole::Owner)
        ->and(ScimUser::query()->sole()->active)->toBeTrue()
        ->and(Activity::query()->where('action', 'scim.owner_kept')->count())->toBe(2);
});

test('people join with the provisioning role picked in settings', function () {
    $workspace = scimWorkspace();
    $role = $workspace->customRoles()->create(['name' => 'Deployers', 'permissions' => []]);
    $workspace->forceFill(['scim_default_role' => 'viewer', 'scim_default_custom_role_id' => $role->id])->save();

    scimProvision($workspace, scimSecret($workspace), oktaUser());

    $ada = User::query()->where('email', 'ada@acme.com')->sole();
    expect($workspace->roleOf($ada))->toBe(WorkspaceRole::Viewer)
        ->and($workspace->customRoleOf($ada)?->id)->toBe($role->id);
});

test('lists page from startIndex, by count', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    foreach (['a', 'b', 'c', 'd', 'e'] as $letter) {
        scimProvision($workspace, $secret, oktaUser("{$letter}@acme.com", strtoupper($letter), 'Test'));
    }

    scimCall('GET', scimUrl($workspace, '/Users?startIndex=2&count=2'), $secret)
        ->assertOk()
        ->assertJsonPath('totalResults', 5)
        ->assertJsonPath('itemsPerPage', 2)
        ->assertJsonPath('startIndex', 2)
        ->assertJsonPath('Resources.0.userName', 'b@acme.com')
        ->assertJsonPath('Resources.1.userName', 'c@acme.com');
    scimCall('GET', scimUrl($workspace, '/Users?count=0'), $secret)
        ->assertJsonPath('totalResults', 5)
        ->assertJsonPath('Resources', []);
    scimCall('GET', scimUrl($workspace, '/Users?startIndex=5&count=10'), $secret)
        ->assertJsonPath('itemsPerPage', 1);
    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('userName sw "a" or userName sw "b"').'&startIndex=2&count=1'), $secret)
        ->assertJsonPath('totalResults', 2)
        ->assertJsonPath('Resources.0.userName', 'b@acme.com');
});

test('users can be found by their work email, and only asked-for attributes come back', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());
    scimProvision($workspace, $secret, oktaUser('grace@acme.com', 'Grace', 'Hopper'));

    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('emails[type eq "work"].value eq "Ada@acme.com"')), $secret)
        ->assertJsonPath('totalResults', 1)
        ->assertJsonPath('Resources.0.id', $id);
    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('emails[type eq "work" and value co "grace"]')), $secret)
        ->assertJsonPath('totalResults', 1);

    $only = scimCall('GET', scimUrl($workspace, "/Users/{$id}?attributes=userName,name.givenName"), $secret)->assertOk();
    expect(array_keys($only->json()))->toEqualCanonicalizing(['schemas', 'id', 'userName', 'name']);
    $without = scimCall('GET', scimUrl($workspace, "/Users/{$id}?excludedAttributes=groups,meta"), $secret)->assertOk();
    expect($without->json())->not->toHaveKeys(['groups', 'meta'])->toHaveKey('userName');
});

test('bad filters and bodies are SCIM errors', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());

    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('userName equals "x"')), $secret)
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidFilter');
    scimCall('GET', scimUrl($workspace, '/Users?filter='.rawurlencode('userName eq "x')), $secret)
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidFilter');

    test()->call('POST', scimUrl($workspace, '/Users'), [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$secret}", 'CONTENT_TYPE' => 'application/scim+json'], 'not json')
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidSyntax');
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'move', 'path' => 'active']))
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidSyntax');
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'remove']))
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'noTarget');
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, ['schemas' => [Scim::PATCH]])
        ->assertStatus(400);
    scimCall('GET', scimUrl($workspace, '/Users/not-a-uuid'), $secret)->assertNotFound();
    scimCall('GET', scimUrl($workspace, '/Users/'.Str::uuid()), $secret)->assertNotFound()->assertJsonPath('status', '404');
});

test('another workspace’s users are out of reach', function () {
    $workspace = scimWorkspace();
    $other = scimWorkspace(domain: 'other.com');
    $id = scimProvision($other, scimSecret($other), oktaUser('ada@other.com'));

    scimCall('GET', scimUrl($workspace, "/Users/{$id}"), scimSecret($workspace))->assertNotFound();
    scimCall('GET', scimUrl($workspace, '/Users'), scimSecret($workspace))->assertJsonPath('totalResults', 0);
});

test('groups are made, found, changed and deleted', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $ada = scimProvision($workspace, $secret, oktaUser());
    $grace = scimProvision($workspace, $secret, oktaUser('grace@acme.com', 'Grace', 'Hopper'));
    $alan = scimProvision($workspace, $secret, oktaUser('alan@acme.com', 'Alan', 'Turing'));

    $created = scimCall('POST', scimUrl($workspace, '/Groups'), $secret, [
        'schemas' => [Scim::GROUP],
        'displayName' => 'Engineering',
        'externalId' => 'grp-1',
        'members' => [['value' => $ada, 'display' => 'ada@acme.com']],
    ])->assertCreated()
        ->assertJsonPath('displayName', 'Engineering')
        ->assertJsonPath('members.0.value', $ada)
        ->assertJsonPath('meta.resourceType', 'Group');
    $id = $created->json('id');

    scimCall('GET', scimUrl($workspace, '/Groups?filter='.rawurlencode('displayName eq "engineering"')), $secret)
        ->assertJsonPath('totalResults', 1)
        ->assertJsonPath('Resources.0.id', $id);
    scimCall('GET', scimUrl($workspace, '/Groups?excludedAttributes=members'), $secret)
        ->assertJsonPath('totalResults', 1)
        ->assertJsonMissingPath('Resources.0.members');
    scimCall('GET', scimUrl($workspace, "/Users/{$ada}"), $secret)->assertJsonPath('groups.0.display', 'Engineering');

    scimCall('PATCH', scimUrl($workspace, "/Groups/{$id}"), $secret, scimPatch(['op' => 'add', 'path' => 'members', 'value' => [['value' => $grace], ['value' => $alan]]]))
        ->assertOk();
    expect(ScimGroup::query()->sole()->members()->count())->toBe(3);

    scimCall('PATCH', scimUrl($workspace, "/Groups/{$id}"), $secret, scimPatch(['op' => 'remove', 'path' => "members[value eq \"{$grace}\"]"]))->assertOk();
    scimCall('PATCH', scimUrl($workspace, "/Groups/{$id}"), $secret, scimPatch(['op' => 'Remove', 'path' => 'members', 'value' => [['value' => $alan]]]))->assertOk();
    expect(ScimGroup::query()->sole()->members()->pluck('uuid')->all())->toBe([$ada]);

    scimCall('PATCH', scimUrl($workspace, "/Groups/{$id}"), $secret, scimPatch(['op' => 'replace', 'value' => ['id' => $id, 'displayName' => 'Platform']]))
        ->assertOk()
        ->assertJsonPath('displayName', 'Platform')
        ->assertJsonPath('id', $id);

    scimCall('PUT', scimUrl($workspace, "/Groups/{$id}"), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Platform'])
        ->assertOk()
        ->assertJsonCount(1, 'members');
    scimCall('PUT', scimUrl($workspace, "/Groups/{$id}"), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Platform', 'members' => [['value' => $grace]]])
        ->assertOk()
        ->assertJsonPath('members.0.value', $grace)
        ->assertJsonCount(1, 'members');

    scimCall('GET', scimUrl($workspace, '/Groups?filter='.rawurlencode("id eq \"{$id}\" and members[value eq \"{$grace}\"]").'&excludedAttributes=members'), $secret)
        ->assertJsonPath('totalResults', 1)
        ->assertJsonMissingPath('Resources.0.members');

    scimCall('DELETE', scimUrl($workspace, "/Groups/{$id}"), $secret)->assertNoContent();
    scimCall('GET', scimUrl($workspace, "/Groups/{$id}"), $secret)->assertNotFound();

    expect(Activity::query()->where('action', 'like', 'scim.group_%')->pluck('action')->unique()->values()->all())
        ->toEqualCanonicalizing(['scim.group_create', 'scim.group_members', 'scim.group_rename', 'scim.group_delete']);
});

test('group names are unique, and members have to be provisioned', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Admins'])->assertCreated();

    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'ADMINS'])
        ->assertStatus(409)
        ->assertJsonPath('scimType', 'uniqueness');
    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Ops', 'members' => [['value' => (string) Str::uuid()]]])
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'invalidValue');
    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP]])
        ->assertStatus(400);
});

test('groups decide roles through the mappings, never the owner’s', function () {
    $workspace = scimWorkspace();
    $workspace->owner->forceFill(['email' => 'boss@acme.com'])->save();
    $secret = scimSecret($workspace);
    $seen = [];
    ScimRoles::fake(function (Workspace $w, array $names) use (&$seen) {
        $seen[] = $names;

        return match (true) {
            in_array('Admins', $names, true) => RoleChoice::parse($w, 'admin'),
            in_array('Auditors', $names, true) => RoleChoice::parse($w, 'viewer'),
            default => null,
        };
    });

    $ada = scimProvision($workspace, $secret, oktaUser());
    $boss = scimProvision($workspace, $secret, oktaUser('boss@acme.com', 'The', 'Boss'));
    $adaUser = User::query()->where('email', 'ada@acme.com')->sole();
    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Member);

    $admins = scimCall('POST', scimUrl($workspace, '/Groups'), $secret, [
        'schemas' => [Scim::GROUP],
        'displayName' => 'Admins',
        'members' => [['value' => $ada], ['value' => $boss]],
    ])->assertCreated()->json('id');

    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Admin)
        ->and($workspace->roleOf($workspace->owner))->toBe(WorkspaceRole::Owner)
        ->and($seen)->toContain(['Admins']);
    $change = Activity::query()->where('action', 'member.role')->sole();
    expect($change->meta)->toMatchArray(['via' => 'scim', 'role' => 'Admin', 'groups' => ['Admins']])
        ->and(ActivityLine::sentence($change))->toBe('Okta (SCIM) gave Ada Lovelace the Admin role');

    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Auditors', 'members' => [['value' => $ada]]])->assertCreated();
    scimCall('PATCH', scimUrl($workspace, "/Groups/{$admins}"), $secret, scimPatch(['op' => 'remove', 'path' => "members[value eq \"{$ada}\"]"]))->assertOk();
    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Viewer);

    $auditors = ScimGroup::query()->where('display_name', 'Auditors')->sole()->uuid;
    scimCall('DELETE', scimUrl($workspace, "/Groups/{$auditors}"), $secret)->assertNoContent();
    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Viewer);

    scimCall('PATCH', scimUrl($workspace, "/Groups/{$admins}"), $secret, scimPatch(['op' => 'add', 'path' => 'members', 'value' => [['value' => $ada]]]))->assertOk();
    scimCall('PATCH', scimUrl($workspace, "/Users/{$ada}"), $secret, scimPatch(['op' => 'replace', 'path' => 'active', 'value' => false]))->assertOk();
    scimCall('PATCH', scimUrl($workspace, "/Users/{$ada}"), $secret, scimPatch(['op' => 'replace', 'path' => 'active', 'value' => true]))->assertOk();
    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Admin);
});

test('groups pushed over SCIM take the roles mapped in single sign-on settings, with no fakes', function () {
    ScimRoles::fake(null);
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Platform admins', 'role' => 'admin', 'custom_role_id' => null]);

    expect(ScimRoles::for($workspace, ['Nobody mapped']))->toBeNull();

    $ada = scimProvision($workspace, $secret, oktaUser());
    $adaUser = User::query()->where('email', 'ada@acme.com')->sole();
    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Member);

    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Platform admins', 'members' => [['value' => $ada]]])->assertCreated();
    expect($workspace->roleOf($adaUser))->toBe(WorkspaceRole::Admin);
});

function scimSettings(Workspace $workspace, string $path): string
{
    return $workspace->url($path);
}

test('managers make a token, shown once, and revoke it', function () {
    $workspace = scimWorkspace();

    $response = $this->actingAs($workspace->owner)
        ->postJson(scimSettings($workspace, '/settings/scim/tokens'), ['name' => 'Okta'])
        ->assertCreated();
    $secret = $response->json('secret');
    $token = WorkspaceScimToken::query()->sole();

    expect($secret)->toStartWith('scim_')
        ->and($token->token_hash)->toBe(hash('sha256', $secret))
        ->and($token->created_by)->toBe($workspace->owner_id)
        ->and($response->json('baseUrl'))->toBe(Scim::baseUrl($workspace))
        ->and(Activity::query()->where('action', 'scim.token_create')->sole()->subject)->toBe('Okta');
    scimCall('GET', scimUrl($workspace, '/Users'), $secret)->assertOk();

    $this->actingAs($workspace->owner)
        ->delete(scimSettings($workspace, "/settings/scim/tokens/{$token->id}"))
        ->assertRedirect();

    expect($token->fresh()->revoked_at)->not->toBeNull()
        ->and(Activity::query()->where('action', 'scim.token_revoke')->exists())->toBeTrue();
    scimCall('GET', scimUrl($workspace, '/Users'), $secret)->assertUnauthorized();
});

test('tokens are on every plan, and for people who manage members', function () {
    $essential = scimWorkspace(Plan::Essential, domain: 'essential.com');
    $this->actingAs($essential->owner)
        ->postJson(scimSettings($essential, '/settings/scim/tokens'), ['name' => 'Okta'])
        ->assertCreated();

    $workspace = scimWorkspace(domain: 'business.com');
    $member = User::factory()->create();
    $workspace->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member)
        ->postJson(scimSettings($workspace, '/settings/scim/tokens'), ['name' => 'Okta'])
        ->assertForbidden();
    [$token] = WorkspaceScimToken::issue($workspace, $workspace->owner, 'Okta');
    $this->actingAs($member)
        ->delete(scimSettings($workspace, "/settings/scim/tokens/{$token->id}"))
        ->assertForbidden();

    $other = scimWorkspace(domain: 'other.com');
    $this->actingAs($other->owner)
        ->delete(scimSettings($other, "/settings/scim/tokens/{$token->id}"))
        ->assertNotFound();

    expect(WorkspaceScimToken::query()->active()->count())->toBe(2);
});

test('the provisioning role is set with the same choices as invites', function () {
    $workspace = scimWorkspace();

    $this->actingAs($workspace->owner)
        ->put(scimSettings($workspace, '/settings/scim/role'), ['role' => 'viewer'])
        ->assertSessionHasNoErrors();
    expect($workspace->fresh()->scim_default_role)->toBe('viewer')
        ->and(Activity::query()->where('action', 'scim.default_role')->sole()->meta['role'])->toBe('Viewer');

    $this->actingAs($workspace->owner)
        ->put(scimSettings($workspace, '/settings/scim/role'), ['role' => 'owner'])
        ->assertSessionHasErrors('role');
    $this->actingAs($workspace->owner)
        ->put(scimSettings($workspace, '/settings/scim/role'), ['role' => 'custom:999'])
        ->assertSessionHasErrors('role');
});

test('the provisioning role can’t have more access than whoever sets it', function () {
    $workspace = scimWorkspace();
    $people = $workspace->customRoles()->create(['name' => 'People', 'permissions' => ['manage-members']]);
    $sam = User::factory()->create();
    $workspace->members()->attach($sam->id, ['role' => WorkspaceRole::Viewer->value, 'custom_role_id' => $people->id]);

    $this->actingAs($sam)
        ->put(scimSettings($workspace, '/settings/scim/role'), ['role' => 'admin'])
        ->assertSessionHasErrors('role');
    $this->actingAs($sam)
        ->put(scimSettings($workspace, '/settings/scim/role'), ['role' => 'viewer'])
        ->assertSessionHasNoErrors();
    expect($workspace->fresh()->scim_default_role)->toBe('viewer');
});

test('the Members page shows provisioning and who it manages', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    scimProvision($workspace, $secret, oktaUser());

    $this->actingAs($workspace->owner)
        ->get(scimSettings($workspace, '/settings/members'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('scim.available', true)
            ->where('scim.baseUrl', Scim::baseUrl($workspace))
            ->where('scim.defaultRole', 'member')
            ->where('scim.verifiedDomains', ['acme.com'])
            ->where('scim.users', 1)
            ->has('scim.tokens', 1)
            ->where('scim.tokens.0.name', 'Okta')
            ->where('scim.events.0.text', 'Okta (SCIM) added Ada Lovelace to the workspace as Member')
            ->where('members', fn ($members) => collect($members)->firstWhere('email', 'ada@acme.com')['scim'] === true
                && collect($members)->firstWhere('role', 'owner')['scim'] === false));

    $member = User::factory()->create();
    $workspace->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member)
        ->get(scimSettings($workspace, '/settings/members'))
        ->assertInertia(fn (Assert $page) => $page->where('scim', null));
});

test('required attributes can’t be removed', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());
    $group = scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Ops'])->json('id');

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'remove', 'path' => 'userName']))
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'mutability');
    scimCall('PATCH', scimUrl($workspace, "/Groups/{$group}"), $secret, scimPatch(['op' => 'remove', 'path' => 'displayName']))
        ->assertStatus(400)
        ->assertJsonPath('scimType', 'mutability');
});

test('searches can be POSTed to .search', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, oktaUser());
    scimProvision($workspace, $secret, oktaUser('grace@acme.com', 'Grace', 'Hopper'));

    $found = scimCall('POST', scimUrl($workspace, '/Users/.search'), $secret, [
        'schemas' => ['urn:ietf:params:scim:api:messages:2.0:SearchRequest'],
        'filter' => 'userName eq "ada@acme.com"',
        'attributes' => ['userName'],
    ])->assertOk()
        ->assertJsonPath('totalResults', 1)
        ->assertJsonPath('Resources.0.id', $id);
    expect(array_keys($found->json('Resources.0')))->toEqualCanonicalizing(['schemas', 'id', 'userName']);
    scimCall('POST', scimUrl($workspace, '/Groups/.search'), $secret, ['startIndex' => 1, 'count' => 10])
        ->assertOk()
        ->assertJsonPath('totalResults', 0);
});

test('extension attributes are selected, excluded and removed one by one or whole', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $id = scimProvision($workspace, $secret, [...oktaUser(), Scim::ENTERPRISE_USER => ['department' => 'Engines', 'division' => 'R&D']]);
    $url = fn (string $query) => scimUrl($workspace, "/Users/{$id}?".$query);

    expect(scimCall('GET', $url('excludedAttributes='.rawurlencode(Scim::ENTERPRISE_USER.':division')), $secret)->json()[Scim::ENTERPRISE_USER])
        ->toBe(['department' => 'Engines'])
        ->and(scimCall('GET', $url('attributes='.rawurlencode(Scim::ENTERPRISE_USER.':division')), $secret)->json()[Scim::ENTERPRISE_USER])
        ->toBe(['division' => 'R&D'])
        ->and(scimCall('GET', $url('attributes=name.givenName'), $secret)->json('name'))
        ->toBe(['givenName' => 'Ada']);

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'remove', 'path' => Scim::ENTERPRISE_USER]))
        ->assertOk()
        ->assertJsonMissingPath('schemas.1');
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimPatch(['op' => 'remove', 'path' => 'emails']))
        ->assertOk()
        ->assertJsonMissingPath('emails');
});

test('provisioning an address whose account never confirmed it removes every way in to that account first', function () {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $elsewhere = Workspace::factory()->create();
    $early = User::factory()->unverified()->create(['email' => 'newhire@acme.com', 'password' => 'correct horse battery staple']);
    $early->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'gh-mallory', 'email' => 'mallory@evil.example']);
    $elsewhere->members()->attach($early, ['role' => 'admin']);
    [$key] = McpToken::issueKey($elsewhere, $early, 'Planted', ['read']);

    // Whoever made it is signed in when the directory provisions the address.
    $this->post('/login', ['email' => 'newhire@acme.com', 'password' => 'correct horse battery staple']);
    $this->assertAuthenticatedAs($early);
    $browser = session()->all();
    auth('web')->forgetUser();
    session()->flush();

    scimCall('POST', scimUrl($workspace, '/Users'), $secret, oktaUser('newhire@acme.com', 'New', 'Hire'))->assertCreated();

    $early->refresh();
    expect($workspace->hasMember($early))->toBeTrue()
        ->and($early->email_verified_at)->not->toBeNull()
        ->and($early->password_set_at)->toBeNull()
        ->and($early->socialAccounts()->count())->toBe(0)
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and(Activity::query()->where('workspace_id', $workspace->id)->where('action', 'scim.account_reclaimed')->exists())->toBeTrue()
        ->and(ActivityLine::describe(new Activity(['action' => 'scim.account_reclaimed', 'meta' => []]), true)['verb'])->toBe('removed every sign-in method from');

    // The password no longer works, and the session from before can't move the account to another address.
    $this->post('/login', ['email' => 'newhire@acme.com', 'password' => 'correct horse battery staple']);
    $this->assertGuest();
    foreach ($browser as $name => $value) {
        session()->put($name, $value);
    }
    auth('web')->forgetUser();
    $this->patch('/settings/profile', ['name' => 'x', 'email' => 'someone@elsewhere.example', 'current_password' => 'correct horse battery staple'])->assertRedirect();
    $this->assertGuest();
    expect($early->fresh()->email)->toBe('newhire@acme.com');
});

test('an unconfirmed account that SCIM can’t speak for is a conflict, not a member', function (string $case) {
    $workspace = scimWorkspace();
    $secret = scimSecret($workspace);
    $email = $case === 'outside the verified domains' ? 'contractor@elsewhere.example' : 'boss@acme.com';
    $existing = User::factory()->unverified()->create(['email' => $email]);
    if ($case === 'an install admin') {
        $existing->forceFill(['is_admin' => true])->save();
    } else {
        // Already a member, so the domain rule alone would let the address through.
        $workspace->members()->attach($existing, ['role' => 'viewer']);
    }

    scimCall('POST', scimUrl($workspace, '/Users'), $secret, oktaUser($email))
        ->assertStatus(409)
        ->assertJsonPath('scimType', 'uniqueness');

    expect(ScimUser::forWorkspace($workspace)->count())->toBe(0)
        ->and($existing->fresh()->email_verified_at)->toBeNull()
        ->and($existing->fresh()->sessions_ended_at)->toBeNull()
        ->and($workspace->roleOf($existing)?->value)->toBe($case === 'an install admin' ? null : 'viewer');
})->with(['outside the verified domains', 'an install admin']);

test('provisioning a confirmed account leaves its sign-in methods alone', function () {
    $workspace = scimWorkspace();
    $existing = User::factory()->create(['email' => 'ada@acme.com']);
    $existing->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'gh-ada', 'email' => 'ada@acme.com']);

    scimCall('POST', scimUrl($workspace, '/Users'), scimSecret($workspace), oktaUser())->assertCreated();

    expect($workspace->hasMember($existing))->toBeTrue()
        ->and($existing->fresh()->password_set_at)->not->toBeNull()
        ->and($existing->socialAccounts()->count())->toBe(1)
        ->and($existing->fresh()->sessions_ended_at)->toBeNull();
});

/**
 * Hal holds a custom role that manages members and nothing else. Ada is an Admin.
 *
 * @return array{Workspace, User, User}
 */
function scimPeopleWorkspace(): array
{
    $workspace = scimWorkspace(Plan::Essential);
    $people = $workspace->customRoles()->create(['name' => 'People', 'permissions' => ['manage-members']]);
    $hal = User::factory()->create(['email' => 'hal@contractor.io']);
    $workspace->members()->attach($hal->id, ['role' => 'viewer', 'custom_role_id' => $people->id]);
    $ada = User::factory()->create(['email' => 'ada@acme.com']);
    $workspace->members()->attach($ada->id, ['role' => 'admin']);

    return [$workspace->refresh(), $hal, $ada];
}

/** @return array<string, mixed> */
function scimActive(bool $active): array
{
    return scimPatch(['op' => 'replace', 'path' => 'active', 'value' => $active]);
}

test('a token can’t be made by someone who couldn’t give the provisioning role themselves', function () {
    [$workspace, $hal] = scimPeopleWorkspace();
    expect($workspace->scim_default_role)->toBe('member');

    $this->actingAs($hal)->postJson(scimSettings($workspace, '/settings/scim/tokens'), ['name' => 'Directory'])
        ->assertStatus(422)
        ->assertJsonPath('errors.name.0', 'People provisioned with SCIM join as Member, which has more access than your role. Pick a lower provisioning role first, or ask someone with that access to make the token.');
    expect(WorkspaceScimToken::forWorkspace($workspace)->exists())->toBeFalse();

    $workspace->forceFill(['scim_default_role' => 'viewer'])->save();
    $this->actingAs($hal)->postJson(scimSettings($workspace, '/settings/scim/tokens'), ['name' => 'Directory'])->assertCreated();
    expect(WorkspaceScimToken::forWorkspace($workspace)->sole()->ceiling)->toBe(['manage-members']);
});

test('a token never brings anyone in with more access than its maker has', function () {
    [$workspace, $hal] = scimPeopleWorkspace();
    $workspace->forceFill(['scim_default_role' => 'viewer'])->save();
    $secret = WorkspaceScimToken::issue($workspace, $hal, 'Directory')[1];
    // Someone with more access raises the provisioning role after the token was made.
    $workspace->forceFill(['scim_default_role' => 'member'])->save();

    scimCall('POST', scimUrl($workspace, '/Users'), $secret, oktaUser('new@acme.com', 'New', 'Person'))
        ->assertStatus(403)
        ->assertJsonPath('detail', 'This SCIM token can’t add people as Member: whoever made it has less access than that. Ask someone with that access to make a new token.');
    expect(User::query()->where('email', 'new@acme.com')->exists())->toBeFalse()
        ->and(ScimUser::forWorkspace($workspace)->exists())->toBeFalse();

    // Hal leaves through the token and comes back: never as more than the role Hal could give.
    $id = scimProvision($workspace, $secret, oktaUser($hal->email, 'Hal', 'Nine'));
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimActive(false))->assertOk();
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimActive(true))->assertStatus(403);
    expect($workspace->hasMember($hal))->toBeFalse();

    $workspace->forceFill(['scim_default_role' => 'viewer'])->save();
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimActive(true))->assertOk();
    expect($workspace->roleOf($hal))->toBe(WorkspaceRole::Viewer)
        ->and($workspace->customRoleOf($hal))->toBeNull();
});

test('a token can’t remove or demote someone with access its maker lacks', function () {
    [$workspace, $hal, $ada] = scimPeopleWorkspace();
    $workspace->forceFill(['scim_default_role' => 'viewer'])->save();
    $secret = WorkspaceScimToken::issue($workspace, $hal, 'Directory')[1];
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Auditors', 'role' => 'viewer', 'custom_role_id' => null]);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Admins', 'role' => 'admin', 'custom_role_id' => null]);

    $id = scimProvision($workspace, $secret, oktaUser($ada->email));
    expect($workspace->roleOf($ada))->toBe(WorkspaceRole::Admin);

    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimActive(false))
        ->assertStatus(403)
        ->assertJsonPath('detail', 'This SCIM token can’t remove ada@acme.com: whoever made it has less access than that. Ask someone with that access to make a new token.');
    scimCall('DELETE', scimUrl($workspace, "/Users/{$id}"), $secret)->assertStatus(403);
    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Auditors', 'members' => [['value' => $id]]])->assertStatus(403);

    expect($workspace->roleOf($ada))->toBe(WorkspaceRole::Admin)
        ->and(ScimUser::forWorkspace($workspace)->sole()->active)->toBeTrue()
        ->and(ScimGroup::forWorkspace($workspace)->exists())->toBeFalse();

    // Nor can it lift anyone to a role its maker couldn't give.
    $new = scimProvision($workspace, $secret, oktaUser('new@acme.com', 'New', 'Person'));
    $newUser = User::query()->where('email', 'new@acme.com')->sole();
    scimCall('POST', scimUrl($workspace, '/Groups'), $secret, ['schemas' => [Scim::GROUP], 'displayName' => 'Admins', 'members' => [['value' => $new]]])->assertStatus(403);
    expect($workspace->roleOf($newUser))->toBe(WorkspaceRole::Viewer);

    // The owner's token does all of it.
    $owners = scimSecret($workspace);
    scimCall('POST', scimUrl($workspace, '/Groups'), $owners, ['schemas' => [Scim::GROUP], 'displayName' => 'Admins', 'members' => [['value' => $new]]])->assertCreated();
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $owners, scimActive(false))->assertOk();
    expect($workspace->roleOf($newUser))->toBe(WorkspaceRole::Admin)
        ->and($workspace->hasMember($ada))->toBeFalse();
});

test('a token follows its maker down, and outlives them only if they made it as an Admin', function () {
    [$workspace, $hal, $ada] = scimPeopleWorkspace();
    $workspace->forceFill(['scim_default_role' => 'viewer'])->save();
    $adas = WorkspaceScimToken::issue($workspace, $ada, 'Okta')[1];
    $hals = WorkspaceScimToken::issue($workspace, $hal, 'Directory')[1];
    $zed = User::factory()->create(['email' => 'zed@acme.com']);
    $workspace->members()->attach($zed->id, ['role' => 'admin']);
    $id = scimProvision($workspace, $adas, oktaUser($zed->email, 'Zed', 'Zed'));

    // Ada is made a Viewer: her token can no longer touch an Admin.
    $workspace->members()->updateExistingPivot($ada->id, ['role' => 'viewer']);
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $adas, scimActive(false))->assertStatus(403);

    // Ada is an Admin again and then leaves: the token she made as an Admin keeps the directory in step.
    $workspace->members()->updateExistingPivot($ada->id, ['role' => 'admin']);
    $workspace->members()->detach($ada->id);
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $adas, scimActive(false))->assertOk();
    expect($workspace->hasMember($zed))->toBeFalse();

    // Hal leaves: the token Hal made with less than that stops changing who is here.
    $people = $workspace->customRoles()->sole();
    $kim = User::factory()->create(['email' => 'kim@acme.com']);
    $workspace->members()->attach($kim->id, ['role' => 'viewer', 'custom_role_id' => $people->id]);
    $kimId = scimProvision($workspace, $hals, oktaUser($kim->email, 'Kim', 'Kim'));
    $workspace->members()->detach($hal->id);
    scimCall('PATCH', scimUrl($workspace, "/Users/{$kimId}"), $hals, scimActive(false))->assertStatus(403);
    expect($workspace->hasMember($kim))->toBeTrue();
});

test('a token made before ceilings were stored goes by what its maker has now', function () {
    [$workspace, $hal, $ada] = scimPeopleWorkspace();
    [$token, $secret] = WorkspaceScimToken::issue($workspace, $hal, 'Old');
    $token->forceFill(['ceiling' => null])->save();

    scimCall('POST', scimUrl($workspace, '/Users'), $secret, oktaUser('new@acme.com', 'New', 'Person'))->assertStatus(403);
    $id = scimProvision($workspace, $secret, oktaUser($ada->email));
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimActive(false))->assertStatus(403);
    expect($workspace->roleOf($ada))->toBe(WorkspaceRole::Admin);

    [$token, $secret] = WorkspaceScimToken::issue($workspace, $workspace->owner, 'Old');
    $token->forceFill(['ceiling' => null])->save();
    scimCall('PATCH', scimUrl($workspace, "/Users/{$id}"), $secret, scimActive(false))->assertOk();
    expect($workspace->hasMember($ada))->toBeFalse();
});
