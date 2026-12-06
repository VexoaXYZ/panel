<?php

use App\Enums\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceDomain;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SsoSession;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Domains\CustomDomains;
use App\Support\Workspaces\Dashboard;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => CustomDomains::forget());

test('the hand-off carries an SSO sign-in, so a workspace that requires SSO lets them in there', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create(['slug' => 'acme']);
    (new WorkspaceDomain)->forceFill([
        'workspace_id' => $workspace->id,
        'purpose' => WorkspaceDomain::DASHBOARD,
        'hostname' => 'ops.acme.test',
        'state' => 'active',
    ])->save();
    CustomDomains::forget();
    $workspace->forceFill(['require_sso' => true])->save();
    $workspace->emailDomains()->create(['domain' => 'acme.com'])->forceFill(['verified_at' => now()])->save();
    $connection = WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => 'oidc', 'name' => 'Okta']);
    $connection->forceFill(['enabled' => true, 'issuer' => 'https://idp.example.com', 'client_id' => 'x'])->save();
    $member = User::factory()->create(['email' => 'ada@acme.com']);
    $workspace->members()->attach($member, ['role' => 'member']);
    $sub = Dashboard::url($workspace->slug);

    $go = $this->actingAs($member)
        ->withSession([GoogleTeamAccess::VIA => 'sso', SsoSession::CONNECTION => $connection->id])
        ->get("{$sub}/domains/go?to=/machines")->headers->get('Location');
    auth()->logout();
    session()->flush();

    $this->get($go)->assertRedirect('/machines');
    expect(session(GoogleTeamAccess::VIA))->toBe('sso')
        ->and(session(SsoSession::CONNECTION))->toBe($connection->id);
    $this->get('https://ops.acme.test/machines')->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/Machines'));
});
