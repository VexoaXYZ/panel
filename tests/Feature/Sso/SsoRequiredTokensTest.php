<?php

use App\Mcp\Scopes;
use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\SsoSession;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Mcp\OAuth;
use App\Support\Metrics\MetricsTokens;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../SsoHelpers.php';

beforeEach(function () {
    config()->set('serveros.coming_soon', false);
    ssoFakeOidc();
});

/** @return array{Workspace, User} */
function requiredSsoWorkspace(bool $require = true): array
{
    $workspace = ssoWorkspace();
    $workspace->forceFill(['require_sso' => $require])->save();
    $member = User::factory()->create(['email' => 'sam@acme.com']);
    $workspace->members()->attach($member, ['role' => 'admin']);

    return [$workspace, $member];
}

/** @return array{McpOAuthClient, string, string} the client, its PKCE verifier and the authorize address */
function requiredSsoAuthorize(object $test, ?Workspace $workspace): array
{
    $client = McpOAuthClient::query()->where('client_id', $test->postJson('/oauth/register', [
        'client_name' => 'An app',
        'redirect_uris' => ['https://app.example/oauth/callback'],
    ])->assertCreated()->json('client_id'))->sole();
    $verifier = Str::random(64);

    return [$client, $verifier, '/oauth/authorize?'.http_build_query(array_filter([
        'response_type' => 'code',
        'client_id' => $client->client_id,
        'redirect_uri' => $client->redirect_uris[0],
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'state' => 'xyz',
        'resource' => $workspace === null ? null : OAuth::resource($workspace),
    ]))];
}

/** @return array<string, mixed> */
function requiredSsoSession(Workspace $workspace): array
{
    return [GoogleTeamAccess::VIA => 'sso', SsoSession::CONNECTION => ssoConnection($workspace)->id];
}

test('a session the dashboard turns away can’t connect an app to a workspace that requires SSO', function () {
    [$workspace, $member] = requiredSsoWorkspace();
    $password = [GoogleTeamAccess::VIA => 'password'];
    $this->actingAs($member)->withSession($password)->get($workspace->url())
        ->assertInertia(fn (Assert $page) => $page->component('auth/SsoRequired'));

    // Asked for by the app, or picked from the list: neither is offered.
    [, , $url] = requiredSsoAuthorize($this, $workspace);
    $this->actingAs($member)->withSession($password)->get($url)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('problem', "{$workspace->name} asks you to sign in with SSO. Sign out, sign in that way, then connect again.")->missing('request'));
    [, , $url] = requiredSsoAuthorize($this, null);
    $this->actingAs($member)->withSession($password)->get($url)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('problem', "{$workspace->name} asks you to sign in with SSO. Sign out, sign in that way, then connect again.")->missing('request'));
    expect(McpOAuthCode::query()->exists())->toBeFalse();

    // Signed in with SSO, the same person connects it.
    [$client, $verifier, $url] = requiredSsoAuthorize($this, $workspace);
    $nonce = null;
    $this->actingAs($member)->withSession(requiredSsoSession($workspace))->get($url)->assertOk()
        ->assertInertia(function (Assert $page) use (&$nonce) {
            $nonce = $page->toArray()['props']['request'] ?? null;
        });
    $location = $this->actingAs($member)->withSession(requiredSsoSession($workspace))
        ->post('/oauth/authorize', ['request' => $nonce, 'decision' => 'approve', 'workspace' => $workspace->id, 'write' => true])
        ->assertSessionHasNoErrors()->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $params);
    expect($params['code'] ?? null)->toBeString();
});

test('a consent page opened before SSO was required can’t be approved after', function () {
    [$workspace, $member] = requiredSsoWorkspace(require: false);
    $password = [GoogleTeamAccess::VIA => 'password'];
    [, , $url] = requiredSsoAuthorize($this, $workspace);
    $nonce = null;
    $this->actingAs($member)->withSession($password)->get($url)->assertOk()
        ->assertInertia(function (Assert $page) use (&$nonce) {
            $nonce = $page->toArray()['props']['request'] ?? null;
        });
    expect($nonce)->not->toBeNull();

    $workspace->forceFill(['require_sso' => true])->save();
    $this->actingAs($member)->withSession($password)
        ->post('/oauth/authorize', ['request' => $nonce, 'decision' => 'approve', 'workspace' => $workspace->id, 'write' => true])
        ->assertSessionHasErrors(['workspace' => "{$workspace->name} asks you to sign in with SSO."]);
    expect(McpOAuthCode::query()->exists())->toBeFalse();
});

test('keys and tokens of someone who has never signed in with SSO stop when SSO is required', function () {
    [$workspace, $member] = requiredSsoWorkspace(require: false);
    [, $mcp] = McpToken::issueKey($workspace, $member, 'Agent', [Scopes::READ]);
    [, $api] = McpToken::issueKey($workspace, $member, 'CI', [Scopes::READ], McpToken::API);
    [, $metrics] = MetricsTokens::issue($workspace, $member, 'Grafana');
    [, $owners] = McpToken::issueKey($workspace, $workspace->owner, 'Owner', [Scopes::READ]);
    $api = fn () => $this->withHeader('Authorization', "Bearer {$api}")->getJson('/api/v1/machines');
    $metrics = fn () => $this->withHeader('Authorization', "Bearer {$metrics}")->get('/api/metrics');

    mcpRequest($workspace, $mcp, 'tools/list')->assertOk();
    $api()->assertOk();
    $metrics()->assertOk();

    $workspace->forceFill(['require_sso' => true])->save();
    $why = "{$workspace->name} requires SSO, and this account hasn’t signed in with it there.";
    mcpRequest($workspace, $mcp, 'tools/list')->assertStatus(403)->assertJsonPath('error.message', $why);
    $api()->assertStatus(403)->assertJsonPath('error.message', $why);
    $metrics()->assertStatus(403);
    mcpRequest($workspace, $owners, 'tools/list')->assertOk();

    // Once the identity provider has signed them in here, what they hold works again.
    $identity = ssoConnection($workspace)->identities()->create(['user_id' => $member->id, 'subject' => 'sam-1', 'email' => $member->email]);
    mcpRequest($workspace, $mcp, 'tools/list')->assertOk();
    $api()->assertOk();
    $metrics()->assertOk();

    // A connection that is switched off signs nobody in, so it speaks for nobody.
    ssoConnection($workspace)->forceFill(['enabled' => false])->save();
    mcpRequest($workspace, $mcp, 'tools/list')->assertStatus(403);
    ssoConnection($workspace)->forceFill(['enabled' => true])->save();
    $identity->delete();
    $api()->assertStatus(403);
});

test('turning Require SSO on disconnects the apps other members connected, and a refresh token doesn’t bring one back', function () {
    [$workspace, $member] = requiredSsoWorkspace(require: false);
    $client = McpOAuthClient::query()->create(['client_id' => 'app-1', 'name' => 'An app', 'redirect_uris' => ['https://app.example/cb']]);
    $connect = fn (User $user, string $refresh) => McpToken::query()->create([
        'workspace_id' => $workspace->id, 'user_id' => $user->id, 'mcp_oauth_client_id' => $client->id, 'kind' => 'oauth', 'name' => 'An app',
        'scopes' => [Scopes::READ], 'token_hash' => McpToken::hash(Str::random(40)), 'token_prefix' => 'soa_', 'refresh_hash' => McpToken::hash($refresh),
        'expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(30),
    ]);
    $theirs = $connect($member, 'sor_theirs');
    $owners = $connect($workspace->owner, 'sor_owners');
    [$key] = McpToken::issueKey($workspace, $member, 'CI', [Scopes::READ], McpToken::API);
    $refresh = fn (string $token) => $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => 'app-1']);

    // Required by hand, without the switch: the app's refresh token is turned down while its owner couldn't get in.
    $workspace->forceFill(['require_sso' => true])->save();
    $refresh('sor_theirs')->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    expect($theirs->fresh()->revoked_at)->toBeNull();
    $workspace->forceFill(['require_sso' => false])->save();

    $this->actingAs($workspace->owner)->put(ssoHost($workspace, '/settings/require-sso'), ['require' => true])->assertSessionHasNoErrors();

    expect($workspace->fresh()->require_sso)->toBeTrue()
        ->and($theirs->fresh()->revoked_at)->not->toBeNull()
        ->and($owners->fresh()->revoked_at)->toBeNull()
        ->and($key->fresh()->revoked_at)->toBeNull();
    $refresh('sor_owners')->assertOk();
});
