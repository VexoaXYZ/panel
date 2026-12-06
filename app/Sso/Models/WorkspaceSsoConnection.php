<?php

namespace App\Sso\Models;

use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceEmailDomain;
use App\Support\Workspaces\RoleChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $workspace_id
 * @property string $uid
 * @property string $type
 * @property string $name
 * @property bool $enabled
 * @property string|null $issuer
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property string $scopes
 * @property array<string, mixed>|null $discovery
 * @property CarbonImmutable|null $discovery_fetched_at
 * @property array<string, mixed>|null $jwks
 * @property CarbonImmutable|null $jwks_fetched_at
 * @property string|null $idp_entity_id
 * @property string|null $idp_sso_url
 * @property list<string>|null $idp_certificates
 * @property string|null $idp_metadata_url
 * @property bool $sign_requests
 * @property bool $want_assertions_signed
 * @property string|null $sp_certificate
 * @property string|null $sp_private_key
 * @property string|null $sp_encryption_certificate
 * @property string|null $sp_encryption_private_key
 * @property string|null $sp_encryption_next_certificate
 * @property string|null $sp_encryption_next_private_key
 * @property bool $require_encrypted_assertions
 * @property string|null $idp_slo_url
 * @property string|null $idp_slo_response_url
 * @property string|null $idp_metadata_slo_url
 * @property CarbonImmutable|null $idp_metadata_refreshed_at
 * @property string|null $idp_metadata_error
 * @property string|null $email_attribute
 * @property string|null $name_attribute
 * @property bool $allow_idp_initiated
 * @property string $default_role
 * @property int|null $default_custom_role_id
 * @property string $group_attribute
 * @property bool $sync_roles
 * @property bool $shared_redirect_uri
 * @property list<string>|null $ceiling
 * @property list<string>|null $proved_trust
 * @property CarbonImmutable|null $tested_at
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Collection<int, WorkspaceEmailDomain> $domains
 */
#[Fillable(['type', 'name'])]
class WorkspaceSsoConnection extends Model
{
    public const array TYPES = ['oidc', 'saml'];

    public const string ENTRA_EMAIL = 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress';

    public const string ENTRA_GROUPS = 'http://schemas.microsoft.com/ws/2008/06/identity/claims/groups';

    public const string ENTRA_NAME = 'http://schemas.microsoft.com/identity/claims/displayname';

    protected $hidden = ['client_secret', 'sp_private_key', 'sp_encryption_private_key', 'sp_encryption_next_private_key'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'client_secret' => 'encrypted',
            'discovery' => 'array',
            'discovery_fetched_at' => 'datetime',
            'jwks' => 'array',
            'jwks_fetched_at' => 'datetime',
            'idp_certificates' => 'array',
            'sign_requests' => 'boolean',
            'want_assertions_signed' => 'boolean',
            'sp_private_key' => 'encrypted',
            'sp_encryption_private_key' => 'encrypted',
            'sp_encryption_next_private_key' => 'encrypted',
            'require_encrypted_assertions' => 'boolean',
            'idp_metadata_refreshed_at' => 'datetime',
            'allow_idp_initiated' => 'boolean',
            'sync_roles' => 'boolean',
            'shared_redirect_uri' => 'boolean',
            'ceiling' => 'array',
            'proved_trust' => 'array',
            'tested_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (WorkspaceSsoConnection $connection): void {
            $connection->uid = $connection->uid ?: Str::lower(Str::random(24));
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uid';
    }

    /** @return HasMany<WorkspaceSsoConnection, Workspace> */
    public static function forWorkspace(Workspace $workspace): HasMany
    {
        return $workspace->hasMany(self::class)->orderBy('id');
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsToMany<WorkspaceEmailDomain, $this> */
    public function domains(): BelongsToMany
    {
        return $this->belongsToMany(WorkspaceEmailDomain::class, 'workspace_sso_connection_domains', 'connection_id', 'email_domain_id')
            ->withTimestamps()
            ->orderBy('domain');
    }

    public function servesEmail(string $email): bool
    {
        $at = strrpos($email, '@');

        return $at !== false && $this->domains()
            ->whereNotNull('verified_at')
            ->where('domain', strtolower(substr($email, $at + 1)))
            ->exists();
    }

    /** @return list<string> */
    public function servedDomains(): array
    {
        return array_values(array_map(strval(...), $this->domains()->whereNotNull('verified_at')->pluck('domain')->all()));
    }

    public function isUsable(): bool
    {
        return $this->enabled && $this->isConfigured();
    }

    /** @return HasMany<TrackedSsoSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(TrackedSsoSession::class, 'connection_id');
    }

    /** @return HasMany<SsoIdentity, $this> */
    public function identities(): HasMany
    {
        return $this->hasMany(SsoIdentity::class, 'connection_id');
    }

    public function isOidc(): bool
    {
        return $this->type === 'oidc';
    }

    public function isSaml(): bool
    {
        return $this->type === 'saml';
    }

    public function isConfigured(): bool
    {
        return $this->isOidc()
            ? filled($this->issuer) && filled($this->client_id)
            : filled($this->idp_entity_id) && filled($this->idp_sso_url) && ($this->idp_certificates ?? []) !== [];
    }

    /**
     * The most this connection may give: what whoever turned it on had, less what anyone who changed it since
     * lacked. A connection from before this was kept gives up to what an Admin has.
     *
     * @return list<WorkspacePermission>
     */
    public function ceiling(): array
    {
        if ($this->ceiling === null) {
            return WorkspaceRole::Admin->permissions();
        }

        return array_values(array_filter(array_map(fn (string $p) => WorkspacePermission::tryFrom($p), $this->ceiling)));
    }

    /** @param  list<WorkspacePermission>  $permissions */
    public function covers(array $permissions): bool
    {
        $ceiling = $this->ceiling();
        foreach ($permissions as $permission) {
            if (in_array($permission, WorkspacePermission::offered(), true) && ! in_array($permission, $ceiling, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whoever changes the connection answers for it from then on. Turning it on is a fresh start; any other change
     * can only lower what it gives.
     */
    public function answeredForBy(User $actor, bool $afresh = false): void
    {
        $held = $this->workspace->permissionsOf($actor);
        if (! $afresh) {
            $ceiling = $this->ceiling();
            $held = array_values(array_filter($held, fn (WorkspacePermission $p) => in_array($p, $ceiling, true)));
        }
        $this->ceiling = array_map(fn (WorkspacePermission $p) => $p->value, $held);
    }

    public function defaultRole(): RoleChoice
    {
        $workspace = $this->workspace;
        if ($this->default_custom_role_id !== null && $workspace->hasCustomRoles()) {
            $custom = $workspace->customRoles()->find($this->default_custom_role_id);
            if ($custom !== null) {
                return RoleChoice::of(WorkspaceRole::Viewer, $custom);
            }
        }
        $role = WorkspaceRole::tryFrom($this->default_role);
        if ($role === null || $role === WorkspaceRole::Owner || ($role->isStaffRole() && ! $workspace->hasStaffRoles())) {
            $role = $workspace->hasStaffRoles() ? WorkspaceRole::Member : WorkspaceRole::Admin;
        }

        return RoleChoice::of($role, null);
    }

    // The address every connection once shared. Only connections made before each had its own still use it.
    public static function redirectUri(): string
    {
        return self::rootUrl('/sso/callback');
    }

    // A provider only sends codes to addresses registered for its client, so a code can't land on another connection's callback.
    public function ownRedirectUri(): string
    {
        return self::rootUrl("/sso/callback/{$this->uid}");
    }

    public function currentRedirectUri(): string
    {
        return $this->shared_redirect_uri ? self::redirectUri() : $this->ownRedirectUri();
    }

    public static function startUrl(Workspace $workspace): string
    {
        return self::rootUrl('/sso/'.$workspace->slug);
    }

    public function connectionStartUrl(): string
    {
        return self::startUrl($this->workspace).'?'.http_build_query(['connection' => $this->uid]);
    }

    public static function backchannelLogoutUrl(): string
    {
        return self::rootUrl('/sso/oidc/backchannel-logout');
    }

    public static function postLogoutRedirectUri(): string
    {
        return self::rootUrl('/login');
    }

    public function slsUrl(): string
    {
        return self::rootUrl("/sso/saml/{$this->uid}/sls");
    }

    public function endSessionEndpoint(): ?string
    {
        $endpoint = $this->discovery['end_session_endpoint'] ?? null;

        return is_string($endpoint) && $endpoint !== '' ? $endpoint : null;
    }

    public function hasIdpLogout(): bool
    {
        return $this->isSaml() ? filled($this->idp_slo_url) : $this->endSessionEndpoint() !== null;
    }

    public function spEntityId(): string
    {
        return $this->metadataUrl();
    }

    public function metadataUrl(): string
    {
        return self::rootUrl("/sso/saml/{$this->uid}/metadata");
    }

    public function acsUrl(): string
    {
        return self::rootUrl("/sso/saml/{$this->uid}/acs");
    }

    public static function rootUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    /** @return array<string, mixed> */
    public function toPageProps(): array
    {
        return [
            'uid' => $this->uid,
            'type' => $this->type,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'configured' => $this->isConfigured(),
            'issuer' => $this->issuer,
            'clientId' => $this->client_id,
            'hasClientSecret' => filled($this->client_secret),
            'scopes' => $this->scopes,
            'idpEntityId' => $this->idp_entity_id,
            'idpSsoUrl' => $this->idp_sso_url,
            'idpCertificates' => array_map(fn (string $cert) => self::describeCertificate($cert), $this->idp_certificates ?? []),
            'idpMetadataUrl' => $this->idp_metadata_url,
            'signRequests' => $this->sign_requests,
            'wantAssertionsSigned' => $this->want_assertions_signed,
            'emailAttribute' => $this->email_attribute,
            'nameAttribute' => $this->name_attribute,
            'allowIdpInitiated' => $this->allow_idp_initiated,
            'defaultRole' => RoleChoice::value($this->default_role, $this->default_custom_role_id),
            'groupAttribute' => $this->group_attribute,
            'syncRoles' => $this->sync_roles,
            'testedAt' => $this->tested_at?->toIso8601String(),
            'lastUsedAt' => $this->last_used_at?->toIso8601String(),
            'acsUrl' => $this->acsUrl(),
            'spEntityId' => $this->spEntityId(),
            'metadataUrl' => $this->metadataUrl(),
            'slsUrl' => $this->slsUrl(),
            'redirectUri' => $this->ownRedirectUri(),
            'sharedRedirectUri' => $this->shared_redirect_uri,
            'startUrl' => $this->connectionStartUrl(),
            'testUrl' => $this->connectionStartUrl().'&test=1',
            'idpSloUrl' => $this->idp_slo_url,
            'idpLogout' => $this->hasIdpLogout(),
            'requireEncryptedAssertions' => $this->require_encrypted_assertions,
            'encryptionCertificate' => filled($this->sp_encryption_certificate) ? self::describePem((string) $this->sp_encryption_certificate) : null,
            'nextEncryptionCertificate' => filled($this->sp_encryption_next_certificate) ? self::describePem((string) $this->sp_encryption_next_certificate) : null,
            'metadataRefreshedAt' => $this->idp_metadata_refreshed_at?->toIso8601String(),
            'metadataError' => $this->idp_metadata_error,
            'domains' => $this->domains->pluck('id')->values()->all(),
            'domainNames' => $this->domains->whereNotNull('verified_at')->pluck('domain')->values()->all(),
        ];
    }

    /** @return array{subject: string|null, expiresAt: string|null, fingerprint: string, sha1: string, sha256: string} */
    public static function describePem(string $pem): array
    {
        $body = (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $pem);
        $der = (string) base64_decode($body, true);
        $pairs = fn (string $hex) => implode(':', str_split(strtoupper($hex), 2));

        return self::describeCertificate($body) + [
            'sha1' => $pairs(hash('sha1', $der)),
            'sha256' => $pairs(hash('sha256', $der)),
        ];
    }

    /** @return array{subject: string|null, expiresAt: string|null, fingerprint: string} */
    public static function describeCertificate(string $cert): array
    {
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($cert, 64, "\n")."-----END CERTIFICATE-----\n";
        $parsed = @openssl_x509_parse($pem);
        $der = base64_decode($cert, true);

        return [
            'subject' => is_array($parsed) && isset($parsed['subject']['CN']) ? (string) (is_array($parsed['subject']['CN']) ? $parsed['subject']['CN'][0] : $parsed['subject']['CN']) : null,
            'expiresAt' => is_array($parsed) && isset($parsed['validTo_time_t']) ? CarbonImmutable::createFromTimestamp((int) $parsed['validTo_time_t'])->toIso8601String() : null,
            'fingerprint' => $der === false ? '' : implode(':', str_split(strtoupper(substr(hash('sha256', $der), 0, 16)), 2)),
        ];
    }
}
