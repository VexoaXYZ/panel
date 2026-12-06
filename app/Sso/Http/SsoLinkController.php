<?php

namespace App\Sso\Http;

use App\Http\Controllers\Controller;
use App\Models\AccountEvent;
use App\Models\User;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SsoException;
use App\Sso\SsoLogin;
use App\Sso\SsoProfile;
use App\Sso\SsoSignIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\HttpFoundation\Response;

class SsoLinkController extends Controller
{
    private const string PENDING = 'sso.link';

    private const int SECONDS = 600;

    private const int TRIES = 5;

    public function __construct(
        private readonly SsoSignIn $signIn,
        private readonly SsoLogin $login,
    ) {}

    /** @param  array<string, string|null>  $ids */
    public static function begin(Request $request, WorkspaceSsoConnection $connection, SsoProfile $profile, User $user, array $ids): void
    {
        $request->session()->put(self::PENDING, [
            'connection' => $connection->id,
            'user' => $user->id,
            'profile' => (array) $profile,
            'ids' => $ids,
            'at' => now()->getTimestamp(),
            'stage' => 'password',
        ]);
    }

    public function show(Request $request): Response
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return $this->expired();
        }

        return Inertia::render('auth/SsoLink', [
            'email' => $pending['user']->email,
            'workspace' => $pending['connection']->workspace->name,
            'connection' => $pending['connection']->name,
            'stage' => $pending['stage'],
        ])->toResponse($request);
    }

    public function password(Request $request): RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return $this->expired();
        }
        $password = $request->validate(['password' => ['required', 'string', 'max:1000']])['password'];
        $user = $pending['user'];
        $this->throttle($user, 'password');

        if ($user->password_set_at === null || ! Hash::check($password, $user->password)) {
            $this->wrong($user, 'password');

            throw ValidationException::withMessages(['password' => __('That password isn’t right.')]);
        }
        RateLimiter::clear($this->key($user));

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(self::PENDING.'.stage', 'code');

            return redirect()->to(WorkspaceSsoConnection::rootUrl(route('sso.link', absolute: false)));
        }

        return $this->finish($request, $pending, 'password');
    }

    public function code(Request $request, TwoFactorAuthenticationProvider $provider): RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return $this->expired();
        }
        $user = $pending['user'];
        if ($pending['stage'] !== 'code' || ! $user->hasEnabledTwoFactorAuthentication()) {
            return redirect()->to(WorkspaceSsoConnection::rootUrl(route('sso.link', absolute: false)));
        }
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:100'],
        ]);
        $field = filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code';
        $this->throttle($user, $field);

        if ($field === 'recovery_code') {
            $recovery = collect($user->recoveryCodes())->first(fn (string $code) => hash_equals($code, (string) $data['recovery_code']));
            if (! is_string($recovery)) {
                $this->wrong($user, 'code');

                throw ValidationException::withMessages(['recovery_code' => __('That recovery code isn’t right.')]);
            }
            $user->replaceRecoveryCode($recovery);
        } elseif (! filled($data['code'] ?? null) || ! $provider->verify((string) Fortify::currentEncrypter()->decrypt((string) $user->two_factor_secret), (string) $data['code'])) {
            $this->wrong($user, 'code');

            throw ValidationException::withMessages(['code' => __('That code isn’t right.')]);
        }
        RateLimiter::clear($this->key($user));

        return $this->finish($request, $pending, $field === 'recovery_code' ? 'recovery_code' : 'password_and_code');
    }

    public function passkeyOptions(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        if ($this->pending($request) === null) {
            return response()->json(['message' => __('That sign-in expired. Start again.')], 419);
        }
        $options = $generate();
        $request->session()->put('passkey.verification_options', WebAuthn::toJson($options));

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function passkey(PasskeyVerificationRequest $request, VerifyPasskey $verify): JsonResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            $this->expired();

            return response()->json(['redirect' => WorkspaceSsoConnection::rootUrl(route('login', absolute: false))]);
        }
        $user = $pending['user'];
        $this->throttle($user, 'credential');
        try {
            $verify($request->credential(), $request->verificationOptions(), $user);
        } catch (ValidationException $e) {
            $this->wrong($user, 'passkey');

            throw $e;
        }
        RateLimiter::clear($this->key($user));

        $response = $this->finish($request, $pending, 'passkey');

        return response()->json(['redirect' => $response->getTargetUrl()]);
    }

    /**
     * @param  array{connection: WorkspaceSsoConnection, user: User, profile: SsoProfile, ids: array<string, string|null>, stage: string}  $pending
     */
    private function finish(Request $request, array $pending, string $proof): RedirectResponse
    {
        $request->session()->forget(self::PENDING);
        try {
            $user = $this->signIn->link($pending['connection'], $pending['profile'], $pending['user'], $proof);
        } catch (SsoException $e) {
            return redirect()->to(WorkspaceSsoConnection::rootUrl(route('login', absolute: false)))->with('oauth_error', $e->getMessage());
        }

        return $this->login->complete($request, $pending['connection'], $user, $pending['ids']);
    }

    /** @return array{connection: WorkspaceSsoConnection, user: User, profile: SsoProfile, ids: array<string, string|null>, stage: string}|null */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || (int) ($pending['at'] ?? 0) < now()->getTimestamp() - self::SECONDS) {
            $request->session()->forget(self::PENDING);

            return null;
        }
        $connection = WorkspaceSsoConnection::query()->whereKey($pending['connection'] ?? 0)->with('workspace')->first();
        $user = User::query()->whereKey($pending['user'] ?? 0)->first();
        $profile = is_array($pending['profile'] ?? null) ? $pending['profile'] : null;
        if ($connection === null || $user === null || $profile === null) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return [
            'connection' => $connection,
            'user' => $user,
            'profile' => new SsoProfile(...$profile),
            'ids' => is_array($pending['ids'] ?? null) ? $pending['ids'] : [],
            'stage' => ($pending['stage'] ?? null) === 'code' ? 'code' : 'password',
        ];
    }

    private function throttle(User $user, string $field): void
    {
        if (RateLimiter::tooManyAttempts($this->key($user), self::TRIES)) {
            throw ValidationException::withMessages([$field => __('Too many tries. Wait :minutes minutes and try again.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($this->key($user)) / 60)),
            ])]);
        }
    }

    private function wrong(User $user, string $reason): void
    {
        RateLimiter::hit($this->key($user), self::SECONDS);
        if ($reason !== 'passkey') {
            AccountEvent::record($user, 'signin.failed', ['reason' => $reason, 'via' => 'sso_link']);
        }
    }

    private function key(User $user): string
    {
        return 'sso-link|'.$user->id;
    }

    private function expired(): RedirectResponse
    {
        return redirect()->to(WorkspaceSsoConnection::rootUrl(route('login', absolute: false)))
            ->with('oauth_error', __('That sign-in expired. Start again.'));
    }
}
