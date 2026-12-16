<?php

namespace App\Sso\Http;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Workspace;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\OidcClient;
use App\Sso\SamlClient;
use App\Sso\SamlLogout;
use App\Sso\SsoException;
use App\Sso\SsoLinkRequired;
use App\Sso\SsoLogin;
use App\Sso\SsoProfile;
use App\Sso\SsoSession;
use App\Sso\SsoSessionTracker;
use App\Sso\SsoSignIn;
use App\Sso\WorkspaceSso;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SsoController extends Controller
{
    private const int RESULT_SECONDS = 300;

    private const int TEST_SECONDS = 900;

    public function __construct(
        private readonly OidcClient $oidc,
        private readonly SamlClient $saml,
        private readonly SamlLogout $samlLogout,
        private readonly SsoSignIn $signIn,
        private readonly SsoSessionTracker $tracker,
        private readonly SsoLogin $login,
    ) {}

    public function start(Request $request, string $slug): Response
    {
        $workspace = Workspace::query()->where('slug', strtolower($slug))->first();
        $test = $request->boolean('test');
        $email = SsoProfile::normalizeEmail($request->query('email') ?? $request->query('login_hint'));

        if ($test) {
            $user = $request->user();
            if ($user === null) {
                return redirect()->guest(route('login'));
            }
            if ($workspace === null || ! Gate::forUser($user)->allows('manageSettings', $workspace)) {
                abort(403);
            }
            $uid = $request->query('connection');
            $connection = is_string($uid) ? WorkspaceSsoConnection::forWorkspace($workspace)->where('uid', $uid)->first() : WorkspaceSsoConnection::forWorkspace($workspace)->first();
            if ($connection === null || ! $connection->isConfigured() || ! $workspace->hasSso()) {
                return $this->testResult($request, $workspace, ['ok' => false, 'error' => 'Fill in the connection’s details first.', 'connection' => $connection?->uid]);
            }
        } else {
            if ($workspace === null || ! $workspace->hasSso()) {
                return $this->failed('We couldn’t find SSO for that workspace. Check the link, or sign in another way.');
            }
            $usable = WorkspaceSso::usableConnections($workspace);
            $uid = $request->query('connection');
            $connection = match (true) {
                is_string($uid) => $usable->firstWhere('uid', $uid),
                $email !== null => WorkspaceSso::connectionForEmail($workspace, $email) ?? ($usable->count() === 1 ? $usable->first() : null),
                default => $usable->count() === 1 ? $usable->first() : null,
            };
            if ($connection === null && $usable->count() > 1 && ! is_string($uid)) {
                return Inertia::render('auth/SsoChooser', [
                    'workspace' => $workspace->name,
                    'connections' => $usable->map(fn (WorkspaceSsoConnection $c) => [
                        'name' => $c->name,
                        'url' => $c->connectionStartUrl(),
                    ])->values()->all(),
                ])->toResponse($request);
            }
            if ($connection === null) {
                return $this->failed('We couldn’t find SSO for that workspace. Check the link, or sign in another way.');
            }
        }

        $state = Str::random(48);
        $flow = ['connection' => $connection->id, 'test' => $test];
        try {
            if ($connection->isOidc()) {
                $flow['nonce'] = Str::random(48);
                $flow['verifier'] = Str::random(64);
                // A test always uses the connection's own address: passing it is what retires the shared one.
                $flow['redirect_uri'] = $test ? $connection->ownRedirectUri() : $connection->currentRedirectUri();
                $flow['issuer'] = (string) $connection->issuer;
                $flow['client_id'] = (string) $connection->client_id;
                $url = $this->oidc->authorizationUrl($connection, $state, $flow['nonce'], $flow['verifier'], $email, $flow['redirect_uri']);
            } else {
                [$url, $flow['request_id']] = $this->saml->loginUrl($connection, $state);
            }
        } catch (SsoException $e) {
            return $test
                ? $this->testResult($request, $workspace, ['ok' => false, 'error' => $e->getMessage(), 'detail' => $e->detail, 'connection' => $connection->uid])
                : $this->failed($e->getMessage());
        }

        SsoSession::putFlow($request, $state, $flow);

        return $request->header('X-Inertia') ? Inertia::location($url) : redirect()->away($url);
    }

    public function callback(Request $request, ?string $connection = null): Response
    {
        $uid = $connection;
        $flow = SsoSession::pullFlow($request, (string) $request->query('state', ''));
        $id = $flow['connection'] ?? null;
        $connection = is_int($id) ? WorkspaceSsoConnection::query()->whereKey($id)->first() : null;
        if ($flow === null || $connection === null || ! $connection->isOidc()) {
            return $this->failed('That sign-in expired or was started in another browser. Start again.');
        }
        // The answer has to come back on the address this sign-in was sent out with, from the provider it was sent to.
        // Checked before the code goes anywhere: a code that landed on another connection's sign-in is never passed on.
        $arrivedAt = $uid === null ? WorkspaceSsoConnection::redirectUri() : WorkspaceSsoConnection::rootUrl('/sso/callback/'.$uid);
        if (($flow['redirect_uri'] ?? null) !== $arrivedAt
            || ($uid === null ? ! $connection->shared_redirect_uri : $uid !== $connection->uid)
            || ($flow['issuer'] ?? null) !== (string) $connection->issuer
            || ($flow['client_id'] ?? null) !== (string) $connection->client_id) {
            return $this->failed('That sign-in came back to the wrong place. Start again.');
        }

        try {
            $this->oidc->checkResponseIssuer($connection, $request->query('iss'));
            if (is_string($error = $request->query('error'))) {
                $description = $request->query('error_description');

                throw new SsoException(
                    $error === 'access_denied' ? 'Your identity provider didn’t let you in. Ask your admin to give you access to ServerOS.' : 'Your identity provider couldn’t sign you in.',
                    $error.(is_string($description) ? ': '.$description : ''),
                );
            }
            $code = $request->query('code');
            if (! is_string($code) || $code === '') {
                throw new SsoException('Your identity provider didn’t finish signing you in. Try again?', 'No code in the callback.');
            }

            $claims = $this->oidc->claims($connection, $code, (string) $flow['verifier'], (string) $flow['nonce'], $arrivedAt);
            $profile = $this->oidc->toProfile($connection, $claims['id'], $claims['userinfo']);
            if ($flow['test'] ?? false) {
                if ($connection->shared_redirect_uri) {
                    $connection->forceFill(['shared_redirect_uri' => false])->save();
                    Activity::record($connection->workspace, 'sso.connection_update', $connection->name, meta: ['changed' => ['redirect_uri']]);
                }

                return $this->testPassed($request, $connection, $profile, array_keys($claims['id'] + $claims['userinfo']));
            }
        } catch (SsoException $e) {
            return $this->fail($request, $connection, $flow, $e);
        }

        return $this->finish($request, $connection, $profile, [
            'oidc_sid' => is_string($claims['id']['sid'] ?? null) ? $claims['id']['sid'] : null,
            'oidc_sub' => $profile->subject,
            'id_token' => $claims['idToken'],
        ]);
    }

    public function metadata(string $connection): Response
    {
        $model = WorkspaceSsoConnection::query()->where('uid', $connection)->where('type', 'saml')->first();
        abort_if($model === null, 404);

        return response($this->saml->metadata($model), 200, ['Content-Type' => 'application/samlmetadata+xml']);
    }

    public function acs(Request $request, string $connection): Response
    {
        $model = WorkspaceSsoConnection::query()->where('uid', $connection)->where('type', 'saml')->first();
        $raw = $request->input('SAMLResponse');
        if ($model === null || ! is_string($raw) || $raw === '') {
            return response('This address takes SAML responses from an identity provider.', 400, ['Content-Type' => 'text/plain']);
        }

        try {
            $result = $this->saml->consume($model, $raw);
            $outcome = [
                'profile' => (array) $result['profile'],
                'inResponseTo' => $result['inResponseTo'],
                'attributes' => array_keys($result['attributes']),
                'ids' => [
                    'saml_name_id' => $result['nameId'],
                    'saml_name_id_format' => $result['nameIdFormat'],
                    'saml_session_index' => $result['sessionIndex'],
                ],
                'encrypted' => $result['encrypted'],
            ];
        } catch (SsoException $e) {
            $outcome = ['error' => $e->getMessage(), 'detail' => $e->detail];
        } catch (Throwable $e) {
            report($e);
            $outcome = ['error' => 'The sign-in from your identity provider couldn’t be read.', 'detail' => null];
        }

        $key = Str::random(48);
        $relay = $request->input('RelayState');
        Cache::put('sso:saml:result:'.$key, $outcome + [
            'connection' => $model->id,
            'relay' => is_string($relay) ? $relay : null,
        ], self::RESULT_SECONDS);

        return redirect()->to(WorkspaceSsoConnection::rootUrl(route('sso.saml.finish', ['connection' => $model->uid, 'key' => $key], false)), 303);
    }

    public function samlFinish(Request $request, string $connection): Response
    {
        $model = WorkspaceSsoConnection::query()->where('uid', $connection)->where('type', 'saml')->first();
        $outcome = Cache::pull('sso:saml:result:'.$request->query('key', ''));
        if ($model === null || ! is_array($outcome) || ($outcome['connection'] ?? null) !== $model->id) {
            return $this->failed('That sign-in expired. Start again.');
        }

        if (isset($outcome['error'])) {
            $flow = is_string($outcome['relay'] ?? null) ? SsoSession::pullFlow($request, $outcome['relay']) : null;
            if (($flow['connection'] ?? null) !== $model->id) {
                $flow = null;
            }

            return $this->fail($request, $model, $flow, new SsoException((string) $outcome['error'], is_string($outcome['detail'] ?? null) ? $outcome['detail'] : null));
        }

        $profile = new SsoProfile(...$outcome['profile']);
        $inResponseTo = $outcome['inResponseTo'] ?? null;
        if (is_string($inResponseTo)) {
            $flow = SsoSession::pullSamlFlow($request, $model->id, $inResponseTo);
            if ($flow === null) {
                return $this->failed('That sign-in was started in another browser, or has already been used. Start again.');
            }
        } else {
            if (! $model->allow_idp_initiated) {
                return $this->failed("{$model->workspace->name} only takes sign-ins started from ServerOS. Sign in from here with SSO.");
            }
            $flow = ['connection' => $model->id, 'test' => false];
        }

        if ($flow['test'] ?? false) {
            $received = array_values(array_filter((array) ($outcome['attributes'] ?? []), 'is_string'));

            return $this->testPassed($request, $model, $profile, $received, ['encrypted' => (bool) ($outcome['encrypted'] ?? false)]);
        }

        return $this->finish($request, $model, $profile, is_array($outcome['ids'] ?? null) ? $outcome['ids'] : []);
    }

    public function sls(Request $request, string $connection): Response
    {
        $model = WorkspaceSsoConnection::query()->where('uid', $connection)->where('type', 'saml')->with('workspace')->first();
        if ($model === null) {
            return response('This address takes SAML logout messages from an identity provider.', 404, ['Content-Type' => 'text/plain']);
        }

        try {
            $message = $this->samlLogout->receive($model, $request);
        } catch (SsoException $e) {
            return response($e->getMessage(), 400, ['Content-Type' => 'text/plain']);
        } catch (Throwable $e) {
            report($e);

            return response('The logout message couldn’t be read.', 400, ['Content-Type' => 'text/plain']);
        }

        if ($message['kind'] === 'response') {
            return redirect()->to(WorkspaceSsoConnection::rootUrl(route('login', absolute: false)));
        }

        $this->tracker->endAtIdp($model, function (Builder $query) use ($message): void {
            $query->where('saml_name_id', $message['nameId']);
            if ($message['sessionIndexes'] !== []) {
                $query->whereIn('saml_session_index', $message['sessionIndexes']);
            }
        }, 'saml');

        // The sessions end whatever state the connection is in. Only a connection in use sends the browser back to its provider.
        $answer = $model->enabled && $model->workspace->hasSso()
            ? $this->samlLogout->answer($model, $message['id'], $message['relayState'], $message['binding'])
            : null;

        return match (true) {
            isset($answer['redirect']) => redirect()->away($answer['redirect']),
            isset($answer['html'], $answer['nonce'], $answer['origin']) => response($answer['html'], 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$answer['nonce']}'; form-action {$answer['origin']}; base-uri 'none'; frame-ancestors 'none'",
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Referrer-Policy' => 'no-referrer',
            ]),
            default => redirect()->to(WorkspaceSsoConnection::rootUrl(route('login', absolute: false))),
        };
    }

    // The spec asks for 200 when it checked out (matched or not), 400 when it didn't.
    public function backchannelLogout(Request $request): JsonResponse
    {
        $token = $request->input('logout_token');
        $headers = ['Cache-Control' => 'no-store'];
        if (! is_string($token) || substr_count($token, '.') !== 2) {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'Send a logout_token.'], 400, $headers);
        }

        $claims = json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true);
        $issuer = is_array($claims) && is_string($claims['iss'] ?? null) ? $claims['iss'] : null;
        $audiences = is_array($claims) ? (is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null]) : [];
        $candidates = $issuer === null ? collect() : WorkspaceSsoConnection::query()
            ->where('type', 'oidc')
            ->where('enabled', true)
            ->where('issuer', $issuer)
            ->whereIn('client_id', array_filter($audiences, 'is_string'))
            ->with('workspace')
            ->orderBy('id')
            ->get()
            ->filter(fn (WorkspaceSsoConnection $connection) => $connection->workspace->hasSso());

        $error = 'The logout token is for no connection here.';
        $passed = 0;
        foreach ($candidates as $connection) {
            try {
                $subject = $this->oidc->verifyLogoutToken($connection, $token);
            } catch (SsoException $e) {
                $error = $e->getMessage();

                continue;
            }
            $passed++;
            $this->tracker->endAtIdp($connection, function (Builder $query) use ($subject): void {
                if ($subject['sid'] !== null) {
                    $query->where('oidc_sid', $subject['sid']);
                }
                if ($subject['sub'] !== null) {
                    $query->where('oidc_sub', $subject['sub']);
                }
            }, 'oidc');
        }

        return $passed > 0
            ? response()->json([], 200, $headers)
            : response()->json(['error' => 'invalid_request', 'error_description' => $error], 400, $headers);
    }

    public function discover(Request $request): Response
    {
        $email = SsoProfile::normalizeEmail($request->input('email'));
        if ($email === null) {
            return back()->withErrors(['sso_email' => 'Enter your work email address.']);
        }
        $domain = substr($email, strrpos($email, '@') + 1);

        $connection = WorkspaceSsoConnection::query()
            ->where('enabled', true)
            ->whereHas('domains', fn ($query) => $query->where('domain', $domain)->whereNotNull('verified_at'))
            ->with('workspace')
            ->first();

        if ($connection === null || ! $connection->workspace->hasSso() || ! $connection->isConfigured()) {
            return back()->withErrors(['sso_email' => 'We couldn’t find SSO for that email. Sign in another way, or ask your admin.']);
        }

        $url = $connection->connectionStartUrl().'&'.http_build_query(['email' => $email]);

        return $request->header('X-Inertia') ? Inertia::location($url) : redirect()->away($url);
    }

    /** @param  array<string, string|null>  $ids */
    private function finish(Request $request, WorkspaceSsoConnection $connection, SsoProfile $profile, array $ids): Response
    {
        try {
            $user = $this->signIn->signIn($connection, $profile);
        } catch (SsoLinkRequired $e) {
            SsoLinkController::begin($request, $connection, $profile, $e->user, $ids);

            return redirect()->to(WorkspaceSsoConnection::rootUrl(route('sso.link', absolute: false)));
        } catch (SsoException $e) {
            return $this->failed($e->getMessage());
        }

        return $this->login->complete($request, $connection, $user, $ids);
    }

    /**
     * @param  array<string, mixed>|null  $flow
     */
    private function fail(Request $request, WorkspaceSsoConnection $connection, ?array $flow, SsoException $e): Response
    {
        if (($flow['test'] ?? false) && $request->user() !== null) {
            Activity::record($connection->workspace, 'sso.connection_test', $connection->name, meta: ['ok' => false]);

            return $this->testResult($request, $connection->workspace, ['ok' => false, 'error' => $e->getMessage(), 'detail' => $e->detail, 'connection' => $connection->uid]);
        }

        return $this->failed($e->getMessage());
    }

    /**
     * @param  list<string>  $received
     * @param  array<string, mixed>  $extra
     */
    private function testPassed(Request $request, WorkspaceSsoConnection $connection, SsoProfile $profile, array $received, array $extra = []): Response
    {
        $preview = $this->signIn->preview($connection, $profile);
        $connection->forceFill(['tested_at' => now()])->save();
        Activity::record($connection->workspace, 'sso.connection_test', $connection->name, meta: ['ok' => true]);

        return $this->testResult($request, $connection->workspace, [
            'ok' => true,
            'connection' => $connection->uid,
            'subject' => $profile->subject,
            'email' => $profile->email,
            'name' => $profile->name,
            'groups' => $profile->groups,
            'received' => array_slice($received, 0, 60),
            ...$preview,
            ...$extra,
        ]);
    }

    /** @param  array<string, mixed>  $result */
    private function testResult(Request $request, Workspace $workspace, array $result): Response
    {
        $key = Str::random(32);
        Cache::put('sso:test:'.$key, $result + ['user' => $request->user()?->id, 'workspace' => $workspace->id, 'at' => now()->toIso8601String()], self::TEST_SECONDS);

        return redirect()->away(rtrim($workspace->url(), '/').'/settings/security?sso_test='.$key.'#single-sign-on');
    }

    /** @return array<string, mixed>|null */
    public static function testOutcome(Request $request, Workspace $workspace): ?array
    {
        $key = $request->query('sso_test');
        $result = is_string($key) && $key !== '' ? Cache::get('sso:test:'.$key) : null;

        if (! is_array($result) || ($result['user'] ?? null) !== $request->user()?->id || ($result['workspace'] ?? null) !== $workspace->id) {
            return null;
        }
        unset($result['user'], $result['workspace']);

        return $result;
    }

    private function failed(string $message): RedirectResponse
    {
        return redirect()->to(WorkspaceSsoConnection::rootUrl(route('login', absolute: false)))->with('oauth_error', $message);
    }
}
