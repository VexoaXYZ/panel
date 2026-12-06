<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Scim\Models\WorkspaceScimToken;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    Notification::fake();
    ssoFakeOidc();
});

/**
 * Sam holds a custom role that edits settings and nothing else.
 *
 * @return array{Workspace, User}
 */
function ceilingWorkspace(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Essential)->create();
    $workspace->emailDomains()->create(['domain' => 'acme.com'])->forceFill(['verified_at' => now()])->save();
    $settings = $workspace->customRoles()->create(['name' => 'Settings', 'permissions' => ['manage-settings']]);
    $sam = User::factory()->create(['email' => 'sam@acme.com']);
    $workspace->members()->attach($sam->id, ['role' => 'viewer', 'custom_role_id' => $settings->id]);

    return [$workspace->refresh(), $sam];
}

/** Make, fill in and turn on a connection in the dashboard, without ever naming a role. */
function ceilingConnect(object $test, Workspace $workspace, User $as): void
{
    $test->actingAs($as);
    $test->post(ssoHost($workspace, '/settings/sso'), ['type' => 'oidc', 'name' => 'IdP'])->assertSessionHasNoErrors();
    $uid = ssoConnection($workspace)->uid;
    $test->put(ssoHost($workspace, "/settings/sso/{$uid}"), ['issuer' => SSO_ISSUER, 'client_id' => 'serveros-client', 'client_secret' => 'shh-secret'])->assertSessionHasNoErrors();
    $test->put(ssoHost($workspace, "/settings/sso/{$uid}/enabled"), ['enabled' => true])->assertSessionHasNoErrors();
    ceilingSignOut($test);
}

function ceilingSignOut(object $test): void
{
    auth()->logout();
    $test->flushSession();
}

test('a connection made by someone who couldn’t give Member brings people in as Viewer', function () {
    [$workspace, $sam] = ceilingWorkspace();
    ceilingConnect($this, $workspace, $sam);

    $connection = ssoConnection($workspace);
    expect($connection->enabled)->toBeTrue()
        ->and($connection->default_role)->toBe('viewer')
        ->and($connection->ceiling)->toBe(['manage-settings']);

    ssoOidcSignIn($this, $workspace, ['sub' => 'new-1', 'email' => 'new@acme.com'])->assertRedirect($workspace->url());
    $new = User::query()->where('email', 'new@acme.com')->sole();
    expect($workspace->roleOf($new))->toBe(WorkspaceRole::Viewer)
        ->and($workspace->allows($new, WorkspacePermission::ManageMachines))->toBeFalse();
});

test('an owner’s new connection still brings people in as Member', function () {
    [$workspace] = ceilingWorkspace();
    ceilingConnect($this, $workspace, $workspace->owner);

    expect(ssoConnection($workspace)->default_role)->toBe('member');
    ssoOidcSignIn($this, $workspace, ['sub' => 'new-1', 'email' => 'new@acme.com'])->assertRedirect($workspace->url());
    expect($workspace->roleOf(User::query()->where('email', 'new@acme.com')->sole()))->toBe(WorkspaceRole::Member);
});

test('a connection is only saved or turned on by someone who could give the role people join with', function () {
    [$workspace, $sam] = ceilingWorkspace();
    $this->actingAs($workspace->owner)->post(ssoHost($workspace, '/settings/sso'), ['type' => 'oidc', 'name' => 'IdP'])->assertSessionHasNoErrors();
    $this->put(ssoHost($workspace, '/settings/sso/'.ssoConnection($workspace)->uid), ['issuer' => SSO_ISSUER, 'client_id' => 'serveros-client', 'client_secret' => 'shh-secret'])->assertSessionHasNoErrors();
    $uid = ssoConnection($workspace)->uid;
    $message = 'People who sign in with IdP join as Member, which has more access than your role. Pick a lower default role, or ask someone with that access to make this change.';

    $this->actingAs($sam);
    $this->put(ssoHost($workspace, "/settings/sso/{$uid}"), ['client_id' => 'sams-client'])->assertSessionHasErrors(['default_role' => $message]);
    $this->put(ssoHost($workspace, "/settings/sso/{$uid}"), ['sync_roles' => true])->assertSessionHasErrors(['default_role' => $message]);
    $this->put(ssoHost($workspace, "/settings/sso/{$uid}/enabled"), ['enabled' => true])->assertSessionHasErrors(['enabled' => $message]);
    $connection = ssoConnection($workspace);
    expect($connection->client_id)->toBe('serveros-client')
        ->and($connection->sync_roles)->toBeFalse()
        ->and($connection->enabled)->toBeFalse();

    // A new name changes nothing about who gets in, and lowering the role is Sam's to do.
    $this->put(ssoHost($workspace, "/settings/sso/{$uid}"), ['name' => 'Company IdP'])->assertSessionHasNoErrors();
    expect(ssoConnection($workspace)->ceiling)->toContain('manage-machines');
    $this->put(ssoHost($workspace, "/settings/sso/{$uid}"), ['default_role' => 'viewer', 'sync_roles' => true])->assertSessionHasNoErrors();
    $this->put(ssoHost($workspace, "/settings/sso/{$uid}/enabled"), ['enabled' => true])->assertSessionHasNoErrors();
    expect(ssoConnection($workspace)->ceiling)->toBe(['manage-settings']);
});

test('a connection gives nobody more than whoever set it up has, whatever groups it sends', function () {
    [$workspace, $sam] = ceilingWorkspace();
    ceilingConnect($this, $workspace, $sam);
    $connection = ssoConnection($workspace);
    $connection->forceFill(['sync_roles' => true])->save();
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Admins', 'role' => 'admin', 'custom_role_id' => null]);
    WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Auditors', 'role' => 'viewer', 'custom_role_id' => null]);

    // Sam's provider says a new person is in Admins.
    ssoOidcSignIn($this, $workspace, ['sub' => 'new-1', 'email' => 'new@acme.com', 'groups' => ['Admins']])->assertRedirect();
    $this->assertGuest();
    expect($workspace->members()->where('email', 'new@acme.com')->exists())->toBeFalse();

    // Role sync lifts nobody above that, and moves nobody down who has more.
    $kim = User::factory()->create(['email' => 'kim@acme.com']);
    $workspace->members()->attach($kim->id, ['role' => 'viewer']);
    $connection->identities()->create(['user_id' => $kim->id, 'subject' => 'kim-1', 'email' => $kim->email]);
    ssoOidcSignIn($this, $workspace, ['sub' => 'kim-1', 'email' => $kim->email, 'groups' => ['Admins']])->assertRedirect($workspace->url());
    expect($workspace->roleOf($kim))->toBe(WorkspaceRole::Viewer);
    ceilingSignOut($this);

    $workspace->members()->updateExistingPivot($kim->id, ['role' => 'member']);
    ssoOidcSignIn($this, $workspace, ['sub' => 'kim-1', 'email' => $kim->email, 'groups' => ['Auditors']])->assertRedirect($workspace->url());
    expect($workspace->roleOf($kim))->toBe(WorkspaceRole::Member);
    ceilingSignOut($this);

    // The owner turns the connection off and on, and answers for it from then on.
    $this->actingAs($workspace->owner);
    $this->put(ssoHost($workspace, "/settings/sso/{$connection->uid}/enabled"), ['enabled' => false])->assertSessionHasNoErrors();
    $this->put(ssoHost($workspace, "/settings/sso/{$connection->uid}/enabled"), ['enabled' => true])->assertSessionHasNoErrors();
    ceilingSignOut($this);
    ssoOidcSignIn($this, $workspace, ['sub' => 'kim-1', 'email' => $kim->email, 'groups' => ['Admins']])->assertRedirect($workspace->url());
    expect($workspace->roleOf($kim))->toBe(WorkspaceRole::Admin);
});

test('a connection’s word alone doesn’t hand over someone with more access than it may give', function () {
    [$workspace, $sam] = ceilingWorkspace();
    ceilingConnect($this, $workspace, $sam);
    $ada = User::factory()->create(['email' => 'ada@acme.com']);
    $ada->forceFill(['password_set_at' => null])->save();
    $workspace->members()->attach($ada->id, ['role' => 'admin']);
    $viv = User::factory()->create(['email' => 'viv@acme.com']);
    $viv->forceFill(['password_set_at' => null])->save();
    $workspace->members()->attach($viv->id, ['role' => 'viewer']);

    ssoOidcSignIn($this, $workspace, ['sub' => 'ada-1', 'email' => $ada->email])->assertRedirect(ssoRoot('/sso/link'));
    $this->assertGuest();
    expect(ssoConnection($workspace)->identities()->where('user_id', $ada->id)->exists())->toBeFalse();
    $this->flushSession();

    ssoOidcSignIn($this, $workspace, ['sub' => 'viv-1', 'email' => $viv->email])->assertRedirect($workspace->url());
    $this->assertAuthenticatedAs($viv);
});

test('group roles are changed only by someone who could give the roles involved', function () {
    [$workspace, $sam] = ceilingWorkspace();
    $admins = WorkspaceSsoRoleMapping::forWorkspace($workspace)->create(['group' => 'Admins', 'role' => 'admin', 'custom_role_id' => null]);
    $this->actingAs($sam);

    $this->put(ssoHost($workspace, "/settings/sso/role-mappings/{$admins->id}"), ['role' => 'viewer'])
        ->assertSessionHasErrors(['role' => 'This group gets a role with access you don’t have, so you can’t change it.']);
    $this->delete(ssoHost($workspace, "/settings/sso/role-mappings/{$admins->id}"))
        ->assertSessionHasErrors(['role' => 'This group gets a role with access you don’t have, so you can’t remove it.']);
    expect($admins->fresh()->role)->toBe('admin');

    // With nothing bringing people in as more than Sam could give, Sam maps a group.
    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'Auditors', 'role' => 'viewer'])->assertSessionHasNoErrors();
    $auditors = WorkspaceSsoRoleMapping::forWorkspace($workspace)->where('group', 'Auditors')->sole();

    // A mapping moves people off the role they join with, so once that role is above Sam's, mappings are too.
    ceilingConnect($this, $workspace, $workspace->owner);
    $this->actingAs($sam);
    $message = 'People with no mapped group join as Member, which has more access than your role, so you can’t change which groups get which roles.';
    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'Everyone', 'role' => 'viewer'])->assertSessionHasErrors(['group' => $message]);
    $this->delete(ssoHost($workspace, "/settings/sso/role-mappings/{$auditors->id}"))->assertSessionHasErrors(['role' => $message]);
    expect(WorkspaceSsoRoleMapping::forWorkspace($workspace)->count())->toBe(2);

    // The same goes for the role SCIM brings people in with.
    ssoConnection($workspace)->forceFill(['default_role' => 'viewer'])->save();
    $this->delete(ssoHost($workspace, "/settings/sso/role-mappings/{$auditors->id}"))->assertSessionHasNoErrors();
    WorkspaceScimToken::issue($workspace, $workspace->owner, 'Okta');
    $this->post(ssoHost($workspace, '/settings/sso/role-mappings'), ['group' => 'Everyone', 'role' => 'viewer'])->assertSessionHasErrors(['group' => $message]);
});
