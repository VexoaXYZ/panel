<?php

use App\Enums\Plan;
use App\Models\Workspace;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Support\Auth\TxtRecords;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    config()->set('services.google.client_id', null);
    config()->set('services.google.client_secret', null);
});

test('without Google sign-in, a domain verified here lets SSO be required', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    WorkspaceSsoConnection::forWorkspace($workspace)->create(['type' => 'oidc', 'name' => 'Okta'])->forceFill([
        'issuer' => SSO_ISSUER,
        'client_id' => 'serveros-client',
        'client_secret' => 'shh-secret',
        'enabled' => true,
        'tested_at' => now(),
    ])->save();

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])
        ->assertSessionHasErrors('require');

    $this->actingAs($workspace->owner)
        ->post(ssoHost($workspace, '/settings/email-domains'), ['domain' => 'acme.com'])
        ->assertSessionHasNoErrors();
    $domain = $workspace->emailDomains()->where('domain', 'acme.com')->sole();
    app(TxtRecords::class)->records[$domain->recordName()] = [$domain->recordValue()];
    $this->actingAs($workspace->owner)->post(ssoHost($workspace, "/settings/email-domains/{$domain->id}/check"));
    expect($domain->fresh()->isVerified())->toBeTrue();

    $this->actingAs($workspace->owner)
        ->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])
        ->assertSessionHasNoErrors();
    expect($workspace->fresh()->require_sso)->toBeTrue();

    $this->actingAs($workspace->owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(ssoHost($workspace, '/settings/security'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sso.verifiedDomains', ['acme.com'])
            ->where('sso.requireSso', true));
});
