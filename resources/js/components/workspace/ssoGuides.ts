import { trans } from 'laravel-vue-i18n';
import type { SsoProvider, SsoType } from './sso';

export function ssoGuide(provider: SsoProvider, type: SsoType): string[] {
    switch (`${provider}:${type}`) {
        case 'okta:saml':
            return [
                trans(
                    'In the Okta admin console, open Applications, then Create App Integration, and pick SAML 2.0.',
                ),
                trans(
                    'Paste the ACS URL into Single sign-on URL, and the entity ID into Audience URI.',
                ),
                trans(
                    'Set Name ID format to EmailAddress. To send groups, add a group attribute statement named groups.',
                ),
                trans(
                    'Open Show Advanced Settings and set Assertion Encryption to Encrypted. Pick AES256-GCM as the encryption algorithm (not the CBC ones, which ServerOS refuses) and RSA-OAEP as the key transport algorithm, then upload the encryption certificate from below.',
                ),
                trans(
                    'Assign people to the app, then copy its metadata URL from the Sign On tab into the box below.',
                ),
                trans(
                    'To log out of Okta too, paste Okta’s single logout URL into IdP logout URL below and save. Then in Okta, tick Enable Single Logout, paste the SLS URL into Single Logout URL and the entity ID into SP Issuer, and upload ServerOS’s signing certificate.',
                ),
            ];
        case 'okta:oidc':
            return [
                trans(
                    'In the Okta admin console, open Applications, then Create App Integration, and pick OIDC with Web Application.',
                ),
                trans('Paste the redirect URI into Sign-in redirect URIs.'),
                trans(
                    'Paste the post-logout redirect URI into Sign-out redirect URIs, so logging out of ServerOS logs out of Okta too.',
                ),
                trans(
                    'Copy the client ID and secret below. The issuer is your Okta address, like https://acme.okta.com.',
                ),
                trans(
                    'To send groups, add a groups claim to the ID token and add groups to the scopes.',
                ),
            ];
        case 'entra:saml':
            return [
                trans(
                    'In the Microsoft Entra admin center, open Enterprise applications, then New application, Create your own application, and pick SAML.',
                ),
                trans(
                    'Under Basic SAML Configuration, paste the entity ID into Identifier, the ACS URL into Reply URL and the SLS URL into Logout Url.',
                ),
                trans(
                    'To send groups, add a group claim under Attributes & Claims. Entra sends group IDs, so map those IDs to roles.',
                ),
                trans(
                    'Leave Token encryption off: Entra only encrypts with AES-CBC, which ServerOS refuses, so turn off Require encrypted assertions below instead. Entra signs every assertion, and the connection still checks that.',
                ),
                trans(
                    'Copy the App Federation Metadata Url into the box below, and assign people or groups to the app.',
                ),
            ];
        case 'entra:oidc':
            return [
                trans(
                    'In the Microsoft Entra admin center, open App registrations, then New registration, with a Web redirect URI.',
                ),
                trans(
                    'Paste the redirect URI there, then add a client secret under Certificates & secrets.',
                ),
                trans(
                    'Add the post-logout redirect URI as another Web redirect URI, so people come back to ServerOS after logging out of Entra.',
                ),
                trans(
                    'The issuer is https://login.microsoftonline.com/your-tenant-id/v2.0.',
                ),
                trans(
                    'To send groups, add a groups claim under Token configuration. Entra sends group IDs.',
                ),
            ];
        case 'google:saml':
            return [
                trans(
                    'In the Google Admin console, open Apps, then Web and mobile apps, Add app, Add custom SAML app.',
                ),
                trans(
                    'Download the IdP metadata and paste it below, or copy the SSO URL and certificate.',
                ),
                trans(
                    'Paste the ACS URL and entity ID into the service provider details, and set Name ID format to EMAIL.',
                ),
                trans(
                    'To send groups, pick them under Group membership and name the attribute groups. Then turn the app on for your people.',
                ),
                trans(
                    'Google’s SAML apps don’t encrypt assertions, so turn off Require encrypted assertions below or every sign-in is refused. Google signs them, and the connection still checks that.',
                ),
            ];
        case 'google:oidc':
            return [
                trans(
                    'In the Google Cloud console, create an OAuth client ID for a web application.',
                ),
                trans('Paste the redirect URI into Authorized redirect URIs.'),
                trans(
                    'The issuer is https://accounts.google.com. Google doesn’t send groups this way, so everyone gets the default role. Use SAML for groups.',
                ),
                trans(
                    'Google has no logout endpoint for apps, so logging out of ServerOS doesn’t log you out of Google.',
                ),
            ];
        case 'keycloak:saml':
            return [
                trans(
                    'In the Keycloak admin console, open your realm, then Clients, Create client. Pick SAML and use the entity ID as the Client ID.',
                ),
                trans(
                    'Add the ACS URL to Valid redirect URIs, set Name ID format to email, and turn on Force name ID format.',
                ),
                trans(
                    'Under Keys, turn on Encrypt assertions and import the encryption certificate from below. Keycloak’s default, AES-256-GCM, is what ServerOS takes; leave it as it is.',
                ),
                trans(
                    'For logout, turn on Front channel logout and paste the SLS URL into Logout Service POST Binding URL and Logout Service Redirect Binding URL under Advanced.',
                ),
                trans(
                    'Copy the realm’s SAML metadata URL, https://your-keycloak/realms/your-realm/protocol/saml/descriptor, into the box below.',
                ),
            ];
        case 'keycloak:oidc':
            return [
                trans(
                    'In the Keycloak admin console, open your realm, then Clients, Create client. Pick OpenID Connect and turn on Client authentication.',
                ),
                trans(
                    'Paste the redirect URI into Valid redirect URIs and the post-logout redirect URI into Valid post logout redirect URIs.',
                ),
                trans(
                    'Paste the back-channel logout URL into Backchannel logout URL, with Backchannel logout session required on. Signing out in Keycloak then signs out of ServerOS too.',
                ),
                trans(
                    'The issuer is https://your-keycloak/realms/your-realm. Copy the client secret from Credentials.',
                ),
            ];
        case 'other:oidc':
            return [
                trans(
                    'Register ServerOS as a web app at your identity provider, with the redirect URI below.',
                ),
                trans(
                    'Copy its issuer URL, client ID and secret below. ServerOS reads the rest from the issuer.',
                ),
                trans(
                    'To map roles, have it send a groups claim in the ID token.',
                ),
                trans(
                    'If it supports OpenID Connect Back-Channel Logout, give it the back-channel logout URL, so logging out there logs out of ServerOS too.',
                ),
            ];
        default:
            return [
                trans(
                    'Add ServerOS as a SAML app at your identity provider, with the ACS URL and entity ID below, or our metadata URL.',
                ),
                trans(
                    'Have it send the email as the NameID or an email attribute, and groups in a groups attribute.',
                ),
                trans(
                    'Have it encrypt assertions to the encryption certificate below (our metadata has it too). If it can’t, turn off Require encrypted assertions.',
                ),
                trans(
                    'Then paste its metadata URL or XML below, or its entity ID, sign-in URL and certificate.',
                ),
            ];
    }
}
