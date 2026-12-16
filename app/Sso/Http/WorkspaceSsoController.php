<?php

namespace App\Sso\Http;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\McpOAuthCode;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmailDomain;
use App\Scim\Models\ScimUser;
use App\Scim\Models\WorkspaceScimToken;
use App\Scim\ScimMembership;
use App\Sso\GroupRoles;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\Models\WorkspaceSsoRoleMapping;
use App\Sso\OidcClient;
use App\Sso\SamlClient;
use App\Sso\SsoException;
use App\Sso\SsoHttp;
use App\Sso\SsoSession;
use App\Sso\SsoTrust;
use App\Sso\WorkspaceSso;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Workspaces\RoleChoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class WorkspaceSsoController extends Controller
{
    private const int LISTED_IDENTITIES = 200;

    public function __construct(
        private readonly OidcClient $oidc,
        private readonly SamlClient $saml,
    ) {}

    /** @return array<string, mixed> */
    public static function props(Request $request, Workspace $workspace): array
    {
        $connections = WorkspaceSsoConnection::forWorkspace($workspace)->with('domains')->withCount('identities')->get();
        $verified = $workspace->emailDomains()->whereNotNull('verified_at')->get();
        $owners = [];
        foreach ($connections as $connection) {
            foreach ($connection->domains as $domain) {
                $owners[$domain->id] = $connection->uid;
            }
        }

        return [
            'available' => $workspace->hasSso(),
            'connections' => $connections->map(fn (WorkspaceSsoConnection $connection) => [
                ...$connection->toPageProps(),
                'idpCertificatesPem' => implode("\n", array_map(
                    fn (string $cert) => "-----BEGIN CERTIFICATE-----\n".chunk_split($cert, 64, "\n").'-----END CERTIFICATE-----',
                    $connection->idp_certificates ?? [],
                )),
                'members' => $connection->identities_count,
                'identities' => $connection->identities()->with('user:id,name,email')->latest('last_login_at')->limit(self::LISTED_IDENTITIES)->get()
                    ->map(fn (SsoIdentity $identity) => [
                        'id' => $identity->id,
                        'name' => $identity->user->name,
                        'email' => $identity->email,
                        'lastLoginAt' => $identity->last_login_at?->toIso8601String(),
                        'canUnlink' => $identity->user_id !== $workspace->owner_id || $request->user()->id === $workspace->owner_id,
                    ])->values()->all(),
            ])->values()->all(),
            'domains' => $verified->map(fn (WorkspaceEmailDomain $domain) => [
                'id' => $domain->id,
                'domain' => $domain->domain,
                'connection' => $owners[$domain->id] ?? null,
            ])->values()->all(),
            'redirectUri' => WorkspaceSsoConnection::redirectUri(),
            'backchannelLogoutUrl' => WorkspaceSsoConnection::backchannelLogoutUrl(),
            'postLogoutRedirectUri' => WorkspaceSsoConnection::postLogoutRedirectUri(),
            'startUrl' => WorkspaceSsoConnection::startUrl($workspace),
            'mappings' => WorkspaceSsoRoleMapping::forWorkspace($workspace)->with('customRole')->get()->map->toPageProps()->values()->all(),
            'requireSso' => $workspace->require_sso,
            'requireGoogle' => $workspace->require_google_sign_in,
            'verifiedDomains' => $verified->pluck('domain')->all(),
            'isOwner' => $workspace->owner_id === $request->user()->id,
            'signedInWithSso' => WorkspaceSso::signedInThrough($workspace, SsoSession::connectionId($request)),
            'test' => SsoController::testOutcome($request, $workspace),
            'hasStaffRoles' => $workspace->hasStaffRoles(),
            'hasCustomRoles' => $workspace->hasCustomRoles(),
            'customRoles' => $workspace->hasCustomRoles()
                ? $workspace->customRoles->map(fn ($role) => ['id' => $role->id, 'name' => $role->name])->values()->all()
                : [],
        ];
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorizeChange($workspace);
        $data = $request->validate([
            'type' => ['required', Rule::in(WorkspaceSsoConnection::TYPES)],
            'name' => ['nullable', 'string', 'max:80'],
            'domains' => ['sometimes', 'array'],
            'domains.*' => ['integer'],
        ]);

        $connection = WorkspaceSsoConnection::forWorkspace($workspace)->make([
            'type' => $data['type'],
            'name' => trim((string) ($data['name'] ?? '')) ?: ($data['type'] === 'saml' ? 'SAML' : 'OpenID Connect'),
        ]);
        $domains = array_key_exists('domains', $data)
            ? $this->domainIds($workspace, $connection, $data['domains'])
            : $workspace->emailDomains()->whereNotNull('verified_at')->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('workspace_sso_connections')
                ->join('workspace_sso_connection_domains', 'workspace_sso_connection_domains.connection_id', '=', 'workspace_sso_connections.id')
                ->whereColumn('workspace_sso_connection_domains.email_domain_id', 'workspace_email_domains.id'))->pluck('id')->all();
        // People join as Member unless whoever makes the connection couldn't give that role themselves.
        $connection->setRelation('workspace', $workspace);
        $connection->default_role = WorkspaceRole::Member->value;
        if (! $workspace->canGrant($request->user(), $connection->defaultRole()->permissions())) {
            $connection->default_role = WorkspaceRole::Viewer->value;
        }
        $this->mustBeAbleToGive($workspace, $connection, $request->user(), 'type');
        $connection->answeredForBy($request->user(), afresh: true);
        $connection->save();
        $connection->domains()->sync($domains);
        try {
            $this->saml->ensureKeys($connection);
        } catch (SsoException $e) {
            throw ValidationException::withMessages(['type' => $e->getMessage()]);
        }
        Activity::record($workspace, 'sso.connection_create', $connection->name, meta: ['type' => $connection->type]);

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, string $connection): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $model = $this->connection($workspace, $connection);
        $wasEnabled = $model->enabled;
        $proved = SsoTrust::proved($model);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'domains' => ['sometimes', 'array'],
            'domains.*' => ['integer'],
            'issuer' => ['sometimes', 'nullable', 'string', 'max:500'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:500'],
            'client_secret' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'scopes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'idp_metadata_xml' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'idp_metadata_url' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'refresh_metadata' => ['sometimes', 'boolean'],
            'idp_entity_id' => ['sometimes', 'nullable', 'string', 'max:500'],
            'idp_sso_url' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'idp_slo_url' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'idp_certificates' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'sign_requests' => ['sometimes', 'boolean'],
            'want_assertions_signed' => ['sometimes', 'boolean'],
            'require_encrypted_assertions' => ['sometimes', 'boolean'],
            'allow_idp_initiated' => ['sometimes', 'boolean'],
            'email_attribute' => ['sometimes', 'nullable', 'string', 'max:255'],
            'name_attribute' => ['sometimes', 'nullable', 'string', 'max:255'],
            'group_attribute' => ['sometimes', 'nullable', 'string', 'max:255'],
            'default_role' => ['sometimes', 'string'],
            'sync_roles' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('name', $data)) {
            $model->name = trim($data['name']);
        }
        if (array_key_exists('group_attribute', $data)) {
            $model->group_attribute = trim((string) $data['group_attribute']) ?: 'groups';
        }
        if (array_key_exists('sync_roles', $data)) {
            $model->sync_roles = (bool) $data['sync_roles'];
        }
        if (array_key_exists('default_role', $data)) {
            $choice = RoleChoice::parse($workspace, $data['default_role']);
            if (is_string($choice)) {
                throw ValidationException::withMessages(['default_role' => $choice]);
            }
            if (! $workspace->canGrant($request->user(), $choice->permissions())) {
                throw ValidationException::withMessages(['default_role' => 'You can’t give a role with more access than your own.']);
            }
            $model->forceFill(['default_role' => $choice->role->value, 'default_custom_role_id' => $choice->custom?->id]);
        }

        $model->isOidc() ? $this->fillOidc($model, $data) : $this->fillSaml($model, $data);

        $domainsChanged = false;
        if (array_key_exists('domains', $data)) {
            $ids = $this->domainIds($workspace, $model, $data['domains']);
            $before = $model->domains()->pluck('workspace_email_domains.id')->sort()->values()->all();
            sort($ids);
            $domainsChanged = $before !== $ids;
        }

        if (! $model->isDirty() && ! $domainsChanged) {
            AuditContext::nothingChanged();

            return back();
        }

        if ($domainsChanged || array_diff(array_keys($model->getDirty()), ['name']) !== []) {
            $this->mustBeAbleToGive($workspace, $model, $request->user(), 'default_role');
            $model->answeredForBy($request->user());
        }

        // A connection pointed at another provider or client is set up again there, with its own redirect URI.
        if ($model->isDirty(['issuer', 'client_id'])) {
            $model->shared_redirect_uri = false;
        }
        $identity = ['issuer', 'client_id', 'client_secret', 'idp_entity_id', 'idp_sso_url', 'idp_certificates', 'want_assertions_signed', 'sign_requests', 'require_encrypted_assertions'];
        $changed = array_keys($model->getDirty());
        if (array_intersect($changed, $identity) !== []) {
            $model->tested_at = null;
        }
        $model->save();
        SsoTrust::settle($model, $proved);
        if ($domainsChanged) {
            $model->domains()->sync($ids ?? []);
            $changed[] = 'domains';
        }
        try {
            $this->saml->ensureKeys($model);
        } catch (SsoException $e) {
            throw ValidationException::withMessages(['sign_requests' => $e->getMessage()]);
        }

        Activity::record($workspace, 'sso.connection_update', $model->name, meta: [
            'changed' => array_values(array_diff($changed, [
                'discovery', 'discovery_fetched_at', 'jwks', 'jwks_fetched_at', 'sp_private_key', 'sp_certificate', 'shared_redirect_uri', 'ceiling', 'proved_trust',
                'sp_encryption_certificate', 'sp_encryption_private_key', 'tested_at', 'idp_metadata_refreshed_at', 'idp_metadata_error',
            ])),
        ]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $wasEnabled && $model->tested_at === null
            ? 'Saved. Run a test sign-in to check it still works.'
            : 'Saved.']);

        return back();
    }

    #[Audited]
    public function updateEnabled(Request $request, Workspace $workspace, string $connection): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $model = $this->connection($workspace, $connection);

        if ($enabled) {
            $this->authorizeChange($workspace);
            if (! $model->isConfigured()) {
                throw ValidationException::withMessages(['enabled' => 'Fill in the connection’s details first.']);
            }
        } elseif ($model->enabled && $this->isLastRequired($workspace, $model)) {
            throw ValidationException::withMessages(['enabled' => 'Turn off Require SSO first, or only the owner could get in.']);
        }

        if ($model->enabled === $enabled) {
            AuditContext::nothingChanged();

            return back();
        }

        if ($enabled) {
            $this->mustBeAbleToGive($workspace, $model, $request->user(), 'enabled');
            $model->answeredForBy($request->user(), afresh: true);
        }
        $model->forceFill(['enabled' => $enabled])->save();
        Activity::record($workspace, $enabled ? 'sso.connection_enable' : 'sso.connection_disable', $model->name);
        Inertia::flash('toast', ['type' => 'success', 'message' => $enabled
            ? "People can sign in with {$model->name} now."
            : "Sign-in with {$model->name} is off."]);

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, string $connection): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $model = $this->connection($workspace, $connection);
        if ($model->enabled && $this->isLastRequired($workspace, $model)) {
            throw ValidationException::withMessages(['connection' => 'Turn off Require SSO first, or only the owner could get in.']);
        }

        $model->delete();
        Activity::record($workspace, 'sso.connection_delete', $model->name, meta: ['type' => $model->type]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'SSO connection removed.']);

        return back();
    }

    #[Audited]
    public function startRotation(Workspace $workspace, string $connection): RedirectResponse
    {
        $this->authorizeChange($workspace, 'rotation');
        $model = $this->connection($workspace, $connection);
        if (! $model->isSaml()) {
            abort(404);
        }
        if (filled($model->sp_encryption_next_certificate)) {
            throw ValidationException::withMessages(['rotation' => 'A rotation is under way already. Finish it first.']);
        }

        try {
            $this->saml->startRotation($model);
        } catch (SsoException $e) {
            throw ValidationException::withMessages(['rotation' => $e->getMessage()]);
        }
        Activity::record($workspace, 'sso.encryption_rotation_start', $model->name);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'New certificate made. Upload it to your identity provider, then finish the rotation.']);

        return back();
    }

    #[Audited]
    public function finishRotation(Workspace $workspace, string $connection): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $model = $this->connection($workspace, $connection);
        if (! $model->isSaml()) {
            abort(404);
        }

        try {
            $this->saml->finishRotation($model);
        } catch (SsoException $e) {
            throw ValidationException::withMessages(['rotation' => $e->getMessage()]);
        }
        Activity::record($workspace, 'sso.encryption_rotation_finish', $model->name);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rotation finished. The old certificate no longer works.']);

        return back();
    }

    public function certificate(Request $request, Workspace $workspace, string $connection): Response
    {
        Gate::authorize('manageSettings', $workspace);
        $model = $this->connection($workspace, $connection);
        if (! $model->isSaml()) {
            abort(404);
        }
        $this->saml->ensureKeys($model);
        $use = $request->query('use', 'encryption');
        $pem = match ($use) {
            'next' => $model->sp_encryption_next_certificate,
            'signing' => $model->sp_certificate,
            'encryption' => $model->sp_encryption_certificate,
            default => null,
        };
        abort_if(blank($pem), 404);

        $file = 'serveros-sso-'.$workspace->slug.'-'.match ($use) {
            'next' => 'encryption-next',
            'signing' => 'signing',
            default => 'encryption',
        }.'.pem';

        return response((string) $pem, 200, [
            'Content-Type' => 'application/x-pem-file',
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
        ]);
    }

    #[Audited]
    public function unlink(Request $request, Workspace $workspace, int $identity): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $model = SsoIdentity::query()->whereKey($identity)->with(['connection', 'user'])->first();
        abort_if($model === null || $model->connection->workspace_id !== $workspace->id, 404);
        abort_if($model->user_id === $workspace->owner_id && $request->user()->id !== $workspace->owner_id, 403, __('Only the owner can unlink their own SSO sign-in.'));

        $model->delete();
        Activity::record($workspace, 'sso.identity_unlink', $model->user->name, meta: [
            'connection' => $model->connection->name,
            'email' => $model->email,
        ]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unlinked. Their next SSO sign-in links them again.']);

        return back();
    }

    #[Audited]
    public function updateRequire(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $require = (bool) $request->validate(['require' => ['required', 'boolean']])['require'];

        if ($require) {
            $this->authorizeChange($workspace, 'require');
            $enabled = WorkspaceSsoConnection::forWorkspace($workspace)->where('enabled', true)->get();
            if ($enabled->isEmpty()) {
                throw ValidationException::withMessages(['require' => 'Turn on an SSO connection first.']);
            }
            if ($enabled->every(fn (WorkspaceSsoConnection $c) => $c->tested_at === null)) {
                throw ValidationException::withMessages(['require' => 'Run a test sign-in that works first.']);
            }
            if ($workspace->require_google_sign_in) {
                throw ValidationException::withMessages(['require' => 'Turn off Require Google sign-in first. Members can only be held to one.']);
            }
            if (! $workspace->emailDomains()->whereNotNull('verified_at')->exists()) {
                throw ValidationException::withMessages(['require' => 'Verify your company’s email domain first.']);
            }
            if ($workspace->owner_id !== $request->user()->id && ! WorkspaceSso::signedInThrough($workspace, SsoSession::connectionId($request))) {
                throw ValidationException::withMessages(['require' => 'Sign in with SSO first, so you can still get in.']);
            }
        }

        if ($workspace->require_sso === $require) {
            AuditContext::nothingChanged();

            return back();
        }

        $workspace->forceFill(['require_sso' => $require])->save();
        if ($require) {
            // Apps connected before the rule were approved by sessions it would now turn away.
            McpToken::query()->active()
                ->where('workspace_id', $workspace->id)
                ->where('kind', 'oauth')
                ->where('user_id', '!=', $workspace->owner_id)
                ->get()
                ->each(fn (McpToken $token) => $token->revoke());
            McpOAuthCode::query()->where('workspace_id', $workspace->id)->where('user_id', '!=', $workspace->owner_id)->whereNull('used_at')->delete();
        }
        Activity::record($workspace, $require ? 'sso.require_on' : 'sso.require_off');
        Inertia::flash('toast', ['type' => 'success', 'message' => $require
            ? 'SSO is now required.'
            : 'SSO is no longer required.']);

        return back();
    }

    #[Audited]
    public function storeMapping(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorizeChange($workspace, 'group');
        $data = $request->validate([
            'group' => ['required', 'string', 'max:255'],
            'role' => ['required', 'string'],
        ]);
        $group = trim($data['group']);
        $choice = $this->mappingRole($workspace, $data['role']);
        $this->mustBeAbleToGiveJoinRoles($workspace, 'group');

        $taken = WorkspaceSsoRoleMapping::forWorkspace($workspace)->get()->contains(fn (WorkspaceSsoRoleMapping $m) => GroupRoles::key($m->group) === GroupRoles::key($group));
        if ($taken) {
            throw ValidationException::withMessages(['group' => 'That group already has a role.']);
        }

        WorkspaceSsoRoleMapping::forWorkspace($workspace)->create([
            'group' => $group,
            'role' => $choice->role->value,
            'custom_role_id' => $choice->custom?->id,
        ]);
        Activity::record($workspace, 'sso.role_mapping_add', $group, meta: ['role' => $choice->label()]);

        return back();
    }

    #[Audited]
    public function updateMapping(Request $request, Workspace $workspace, WorkspaceSsoRoleMapping $mapping): RedirectResponse
    {
        $this->authorizeChange($workspace, 'role');
        abort_unless($mapping->workspace_id === $workspace->id, 404);
        $choice = $this->mappingRole($workspace, $request->validate(['role' => ['required', 'string']])['role']);
        $this->mustBeAbleToGiveMapped($workspace, $mapping, 'change');
        $this->mustBeAbleToGiveJoinRoles($workspace, 'role');

        if ($choice->matches($mapping->role, $mapping->custom_role_id)) {
            AuditContext::nothingChanged();

            return back();
        }

        $mapping->forceFill(['role' => $choice->role->value, 'custom_role_id' => $choice->custom?->id])->save();
        Activity::record($workspace, 'sso.role_mapping_update', $mapping->group, meta: ['role' => $choice->label()]);

        return back();
    }

    #[Audited]
    public function destroyMapping(Workspace $workspace, WorkspaceSsoRoleMapping $mapping): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        abort_unless($mapping->workspace_id === $workspace->id, 404);
        $this->mustBeAbleToGiveMapped($workspace, $mapping, 'remove');
        $this->mustBeAbleToGiveJoinRoles($workspace, 'role');

        $mapping->delete();
        Activity::record($workspace, 'sso.role_mapping_remove', $mapping->group);

        return back();
    }

    #[Audited]
    public function signInAgain(Request $request, Workspace $workspace): Response
    {
        $email = (string) $request->user()?->email;
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        AuditContext::nothingChanged();

        $request->session()->put('url.intended', $workspace->url());
        $connection = WorkspaceSso::connectionForEmail($workspace, $email);

        return Inertia::location($connection !== null
            ? $connection->connectionStartUrl()
            : WorkspaceSsoConnection::startUrl($workspace));
    }

    /** @param  array<string, mixed>  $data */
    private function fillOidc(WorkspaceSsoConnection $connection, array $data): void
    {
        foreach (['client_id', 'scopes'] as $field) {
            if (array_key_exists($field, $data)) {
                $connection->{$field} = trim((string) $data[$field]) ?: ($field === 'scopes' ? 'openid email profile' : null);
            }
        }
        if (filled($data['client_secret'] ?? null)) {
            $connection->client_secret = trim((string) $data['client_secret']);
        }

        if (array_key_exists('issuer', $data)) {
            $issuer = trim((string) $data['issuer']);
            if ($issuer === '') {
                $connection->issuer = null;
            } elseif ($issuer !== $connection->issuer || $connection->discovery === null) {
                if (($problem = SsoHttp::problemWith($issuer)) !== null) {
                    throw ValidationException::withMessages(['issuer' => $problem]);
                }
                try {
                    $discovery = $this->oidc->fetchDiscovery($issuer);
                } catch (SsoException $e) {
                    throw ValidationException::withMessages(['issuer' => $e->getMessage().($e->detail !== null ? ' '.$e->detail : '')]);
                }
                $connection->forceFill([
                    // Exactly as the provider writes it: tokens must match.
                    'issuer' => (string) $discovery['issuer'],
                    'discovery' => $discovery,
                    'discovery_fetched_at' => now(),
                    'jwks' => null,
                    'jwks_fetched_at' => null,
                ]);
            }
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fillSaml(WorkspaceSsoConnection $connection, array $data): void
    {
        $xml = trim((string) ($data['idp_metadata_xml'] ?? ''));
        $url = trim((string) ($data['idp_metadata_url'] ?? ''));
        if (array_key_exists('idp_metadata_url', $data)) {
            $connection->idp_metadata_url = $url ?: null;
        }
        if ($xml !== '' || ($url !== '' && ($url !== $connection->getOriginal('idp_metadata_url') || ($data['refresh_metadata'] ?? false)))) {
            try {
                $parsed = $this->saml->parseMetadata($xml !== '' ? $xml : $this->saml->fetchMetadata($url));
            } catch (SsoException $e) {
                throw ValidationException::withMessages([$xml !== '' ? 'idp_metadata_xml' : 'idp_metadata_url' => $e->getMessage()]);
            }
            $data['idp_entity_id'] = $parsed['entityId'];
            $data['idp_sso_url'] = $parsed['ssoUrl'];
            $connection->idp_certificates = $parsed['certificates'];
            $typed = trim((string) ($data['idp_slo_url'] ?? $connection->idp_slo_url));
            if ($typed === '' || $typed === $connection->idp_metadata_slo_url) {
                $data['idp_slo_url'] = $parsed['sloUrl'];
                $connection->idp_slo_response_url = $parsed['sloResponseUrl'];
            }
            $connection->idp_metadata_slo_url = $parsed['sloUrl'];
            if ($xml === '') {
                $connection->forceFill(['idp_metadata_refreshed_at' => now(), 'idp_metadata_error' => null]);
            }
            unset($data['idp_certificates']);
        }

        foreach (['idp_entity_id', 'email_attribute', 'name_attribute'] as $field) {
            if (array_key_exists($field, $data)) {
                $connection->{$field} = trim((string) $data[$field]) ?: null;
            }
        }
        foreach (['idp_sso_url' => 'The sign-in URL needs to start with https://.', 'idp_slo_url' => 'The logout URL needs to start with https://.'] as $field => $message) {
            if (array_key_exists($field, $data)) {
                $value = trim((string) $data[$field]);
                if ($value !== '' && ! SsoHttp::isBrowserSafe($value)) {
                    throw ValidationException::withMessages([$field => $message]);
                }
                $connection->{$field} = $value ?: null;
            }
        }
        if (array_key_exists('idp_certificates', $data)) {
            $connection->idp_certificates = $this->certificates((string) $data['idp_certificates']);
        }
        foreach (['want_assertions_signed', 'allow_idp_initiated', 'sign_requests', 'require_encrypted_assertions'] as $field) {
            if (array_key_exists($field, $data)) {
                $connection->{$field} = (bool) $data[$field];
            }
        }
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function domainIds(Workspace $workspace, WorkspaceSsoConnection $connection, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $domains = $workspace->emailDomains()->whereNotNull('verified_at')->whereKey($ids)->get();
        if ($domains->count() !== count($ids)) {
            throw ValidationException::withMessages(['domains' => 'Pick from your verified domains.']);
        }
        foreach ($domains as $domain) {
            $other = WorkspaceSsoConnection::query()
                ->whereHas('domains', fn ($query) => $query->whereKey($domain->id))
                ->get()
                ->first(fn (WorkspaceSsoConnection $c) => $c->id !== $connection->id);
            if ($other !== null) {
                throw ValidationException::withMessages(['domains' => "{$domain->domain} already signs in through {$other->name}."]);
            }
        }

        return $ids;
    }

    private function isLastRequired(Workspace $workspace, WorkspaceSsoConnection $connection): bool
    {
        return $workspace->require_sso
            && ! WorkspaceSsoConnection::forWorkspace($workspace)->where('enabled', true)->whereKeyNot($connection->id)->exists();
    }

    /** @return list<string> */
    private function certificates(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $text, $matches);
        $blocks = $matches[1] !== [] ? $matches[1] : [$text];

        $out = [];
        foreach ($blocks as $block) {
            $cert = SamlClient::normalizeCertificate($block);
            if ($cert === null) {
                throw ValidationException::withMessages(['idp_certificates' => 'That doesn’t look like an X.509 certificate.']);
            }
            $out[] = $cert;
        }

        return array_values(array_unique($out));
    }

    private function mappingRole(Workspace $workspace, mixed $value): RoleChoice
    {
        $choice = RoleChoice::parse($workspace, $value);
        if (is_string($choice)) {
            throw ValidationException::withMessages(['role' => $choice]);
        }
        if (! $workspace->canGrant(request()->user(), $choice->permissions())) {
            throw ValidationException::withMessages(['role' => 'You can’t give a role with more access than your own.']);
        }

        return $choice;
    }

    /**
     * Nobody saves or turns on a connection that brings people in with more access than they have themselves.
     */
    private function mustBeAbleToGive(Workspace $workspace, WorkspaceSsoConnection $connection, User $actor, string $field): void
    {
        $joinAs = $connection->defaultRole();
        if (! $workspace->canGrant($actor, $joinAs->permissions())) {
            throw ValidationException::withMessages([$field => "People who sign in with {$connection->name} join as {$joinAs->label()}, which has more access than your role. Pick a lower default role, or ask someone with that access to make this change."]);
        }
    }

    /**
     * A mapping moves people off the role they would join with, and taking one away moves them back, so changing
     * one takes a role that could give those roles too.
     */
    private function mustBeAbleToGiveJoinRoles(Workspace $workspace, string $field): void
    {
        $roles = WorkspaceSsoConnection::forWorkspace($workspace)->get()->map(fn (WorkspaceSsoConnection $c) => $c->setRelation('workspace', $workspace)->defaultRole())->all();
        if (ScimUser::forWorkspace($workspace)->exists() || WorkspaceScimToken::forWorkspace($workspace)->active()->exists()) {
            $roles[] = ScimMembership::defaultRole($workspace);
        }
        foreach ($roles as $role) {
            if (! $workspace->canGrant(request()->user(), $role->permissions())) {
                throw ValidationException::withMessages([$field => "People with no mapped group join as {$role->label()}, which has more access than your role, so you can’t change which groups get which roles."]);
            }
        }
    }

    private function mustBeAbleToGiveMapped(Workspace $workspace, WorkspaceSsoRoleMapping $mapping, string $doing): void
    {
        $custom = $mapping->custom_role_id === null ? null : $mapping->customRole;
        $role = WorkspaceRole::tryFrom($mapping->role) ?? WorkspaceRole::Viewer;
        $permissions = Workspace::permissionsFor($custom !== null ? WorkspaceRole::Viewer : $role, $custom);
        if (! $workspace->canGrant(request()->user(), $permissions)) {
            throw ValidationException::withMessages(['role' => "This group gets a role with access you don’t have, so you can’t {$doing} it."]);
        }
    }

    private function connection(Workspace $workspace, string $uid): WorkspaceSsoConnection
    {
        $connection = WorkspaceSsoConnection::forWorkspace($workspace)->where('uid', $uid)->first();
        abort_if($connection === null, 404);

        return $connection;
    }

    private function authorizeChange(Workspace $workspace, string $field = 'type'): void
    {
        Gate::authorize('manageSettings', $workspace);
        if (! $workspace->hasSso()) {
            throw ValidationException::withMessages([$field => 'Single sign-on needs a plan. Choose one first.']);
        }
    }
}
