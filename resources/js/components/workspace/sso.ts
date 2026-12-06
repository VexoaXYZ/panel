export type SsoType = 'oidc' | 'saml';

export type SsoCertificate = {
    subject: string | null;
    expiresAt: string | null;
    fingerprint: string;
};

export type SsoOwnCertificate = SsoCertificate & {
    sha1: string;
    sha256: string;
};

export type SsoIdentity = {
    id: number;
    name: string;
    email: string;
    lastLoginAt: string | null;
    canUnlink: boolean;
};

export type SsoConnection = {
    uid: string;
    type: SsoType;
    name: string;
    enabled: boolean;
    configured: boolean;
    issuer: string | null;
    clientId: string | null;
    hasClientSecret: boolean;
    scopes: string;
    idpEntityId: string | null;
    idpSsoUrl: string | null;
    idpSloUrl: string | null;
    idpCertificates: SsoCertificate[];
    idpCertificatesPem: string;
    idpMetadataUrl: string | null;
    signRequests: boolean;
    wantAssertionsSigned: boolean;
    requireEncryptedAssertions: boolean;
    encryptionCertificate: SsoOwnCertificate | null;
    nextEncryptionCertificate: SsoOwnCertificate | null;
    emailAttribute: string | null;
    nameAttribute: string | null;
    allowIdpInitiated: boolean;
    defaultRole: string;
    groupAttribute: string;
    syncRoles: boolean;
    testedAt: string | null;
    lastUsedAt: string | null;
    acsUrl: string;
    spEntityId: string;
    metadataUrl: string;
    slsUrl: string;
    redirectUri: string;
    sharedRedirectUri: boolean;
    startUrl: string;
    testUrl: string;
    idpLogout: boolean;
    metadataRefreshedAt: string | null;
    metadataError: string | null;
    domains: number[];
    domainNames: string[];
    members: number;
    identities: SsoIdentity[];
};

export type SsoDomain = {
    id: number;
    domain: string;
    connection: string | null;
};

export type SsoMapping = {
    id: number;
    group: string;
    role: string;
    label: string;
};

export type SsoTest = {
    ok: boolean;
    at: string;
    connection?: string | null;
    error?: string;
    detail?: string | null;
    subject?: string;
    email?: string;
    name?: string | null;
    groups?: string[];
    received?: string[];
    role?: string;
    domainVerified?: boolean;
    linked?: boolean;
    encrypted?: boolean;
};

export type Sso = {
    available: boolean;
    connections: SsoConnection[];
    domains: SsoDomain[];
    redirectUri: string;
    backchannelLogoutUrl: string;
    postLogoutRedirectUri: string;
    startUrl: string;
    mappings: SsoMapping[];
    requireSso: boolean;
    requireGoogle: boolean;
    verifiedDomains: string[];
    isOwner: boolean;
    signedInWithSso: boolean;
    test: SsoTest | null;
    hasStaffRoles: boolean;
    hasCustomRoles: boolean;
    customRoles: { id: number; name: string }[];
};

export type SsoProvider = 'okta' | 'entra' | 'google' | 'keycloak' | 'other';

export function providerFromName(name: string): SsoProvider {
    const lower = name.toLowerCase();
    if (lower.includes('okta')) return 'okta';
    if (
        lower.includes('entra') ||
        lower.includes('azure') ||
        lower.includes('microsoft')
    )
        return 'entra';
    if (lower.includes('google')) return 'google';
    if (lower.includes('keycloak')) return 'keycloak';
    return 'other';
}
