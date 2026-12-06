<?php

use App\Enums\Plan;
use App\Models\Workspace;
use App\Scim\Models\WorkspaceScimToken;
use App\Scim\Scim;
use App\Support\Auth\TxtRecords;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    config()->set('services.google.client_id', null);
    config()->set('services.google.client_secret', null);
});

test('without Google sign-in, a domain verified here lets SCIM add people', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $secret = WorkspaceScimToken::issue($workspace, $workspace->owner, 'Okta')[1];
    $post = fn (string $email) => $this->call('POST', Scim::baseUrl($workspace).'/Users', [], [], [], [
        'CONTENT_TYPE' => 'application/scim+json',
        'HTTP_ACCEPT' => 'application/scim+json',
        'HTTP_AUTHORIZATION' => "Bearer {$secret}",
    ], (string) json_encode([
        'schemas' => [Scim::USER],
        'userName' => $email,
        'name' => ['givenName' => 'Ada', 'familyName' => 'Lovelace'],
        'emails' => [['primary' => true, 'value' => $email, 'type' => 'work']],
        'active' => true,
    ]));

    expect($post('ada@acme.com')->status())->toBeGreaterThanOrEqual(400);

    $this->actingAs($workspace->owner)
        ->post(ssoHost($workspace, '/settings/email-domains'), ['domain' => 'acme.com'])
        ->assertSessionHasNoErrors();
    $domain = $workspace->emailDomains()->where('domain', 'acme.com')->sole();
    app(TxtRecords::class)->records[$domain->recordName()] = [$domain->recordValue()];
    $this->actingAs($workspace->owner)->post(ssoHost($workspace, "/settings/email-domains/{$domain->id}/check"));

    $post('ada@acme.com')->assertCreated();
    expect($workspace->members()->where('email', 'ada@acme.com')->exists())->toBeTrue();
});
