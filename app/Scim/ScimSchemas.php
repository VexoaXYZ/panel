<?php

namespace App\Scim;

use App\Models\Workspace;

final class ScimSchemas
{
    /** @return array<string, mixed> */
    public static function serviceProviderConfig(Workspace $workspace): array
    {
        return [
            'schemas' => [Scim::SERVICE_PROVIDER_CONFIG],
            'patch' => ['supported' => true],
            'bulk' => ['supported' => false, 'maxOperations' => 0, 'maxPayloadSize' => 0],
            'filter' => ['supported' => true, 'maxResults' => Scim::MAX_RESULTS],
            'changePassword' => ['supported' => false],
            'sort' => ['supported' => false],
            'etag' => ['supported' => false],
            'authenticationSchemes' => [[
                'type' => 'oauthbearertoken',
                'name' => 'Bearer token',
                'description' => 'A SCIM token made in the workspace’s Members settings, sent as Authorization: Bearer.',
                'primary' => true,
            ]],
            'meta' => [
                'resourceType' => 'ServiceProviderConfig',
                'location' => Scim::baseUrl($workspace).'/ServiceProviderConfig',
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function resourceTypes(Workspace $workspace): array
    {
        return [
            [
                'schemas' => [Scim::RESOURCE_TYPE],
                'id' => 'User',
                'name' => 'User',
                'endpoint' => '/Users',
                'description' => 'A person in the workspace',
                'schema' => Scim::USER,
                'schemaExtensions' => [['schema' => Scim::ENTERPRISE_USER, 'required' => false]],
                'meta' => ['resourceType' => 'ResourceType', 'location' => Scim::baseUrl($workspace).'/ResourceTypes/User'],
            ],
            [
                'schemas' => [Scim::RESOURCE_TYPE],
                'id' => 'Group',
                'name' => 'Group',
                'endpoint' => '/Groups',
                'description' => 'A group from the identity provider',
                'schema' => Scim::GROUP,
                'meta' => ['resourceType' => 'ResourceType', 'location' => Scim::baseUrl($workspace).'/ResourceTypes/Group'],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function schemas(Workspace $workspace): array
    {
        $schema = fn (string $id, string $name, string $description, array $attributes) => [
            'schemas' => [Scim::SCHEMA],
            'id' => $id,
            'name' => $name,
            'description' => $description,
            'attributes' => $attributes,
            'meta' => ['resourceType' => 'Schema', 'location' => Scim::baseUrl($workspace).'/Schemas/'.$id],
        ];

        return [
            $schema(Scim::USER, 'User', 'User Account', [
                self::attribute('userName', 'string', 'The identity provider’s unique name for the user, usually their email.', required: true, uniqueness: 'server'),
                self::attribute('name', 'complex', 'The user’s name.', sub: [
                    self::attribute('formatted', 'string', 'The full name.'),
                    self::attribute('familyName', 'string', 'The family name.'),
                    self::attribute('givenName', 'string', 'The given name.'),
                    self::attribute('middleName', 'string', 'The middle name.'),
                    self::attribute('honorificPrefix', 'string', 'A title, like Ms.'),
                    self::attribute('honorificSuffix', 'string', 'A suffix, like III.'),
                ]),
                self::attribute('displayName', 'string', 'The name shown for the user.'),
                self::attribute('nickName', 'string', 'A casual name.'),
                self::attribute('title', 'string', 'Their job title.'),
                self::attribute('userType', 'string', 'What kind of user they are.'),
                self::attribute('preferredLanguage', 'string', 'Their preferred language.'),
                self::attribute('locale', 'string', 'Their locale.'),
                self::attribute('timezone', 'string', 'Their time zone.'),
                self::attribute('active', 'boolean', 'Whether they’re in the workspace. False removes them.'),
                self::multiValued('emails', 'Email addresses. The primary or work one is the one used.', ['work', 'home', 'other']),
                self::multiValued('phoneNumbers', 'Phone numbers.', ['work', 'home', 'mobile', 'fax', 'pager', 'other']),
                self::attribute('groups', 'complex', 'The groups they’re in.', multi: true, mutability: 'readOnly', sub: [
                    self::attribute('value', 'string', 'The group’s id.', mutability: 'readOnly'),
                    self::attribute('$ref', 'reference', 'The group’s URL.', mutability: 'readOnly'),
                    self::attribute('display', 'string', 'The group’s name.', mutability: 'readOnly'),
                    self::attribute('type', 'string', 'direct.', mutability: 'readOnly'),
                ]),
            ]),
            $schema(Scim::GROUP, 'Group', 'Group', [
                self::attribute('displayName', 'string', 'The group’s name.', required: true, uniqueness: 'server'),
                self::attribute('members', 'complex', 'The users in the group.', multi: true, sub: [
                    self::attribute('value', 'string', 'The user’s id.', mutability: 'immutable'),
                    self::attribute('$ref', 'reference', 'The user’s URL.', mutability: 'immutable'),
                    self::attribute('display', 'string', 'The user’s userName.', mutability: 'readOnly'),
                    self::attribute('type', 'string', 'User.', mutability: 'immutable'),
                ]),
            ]),
            $schema(Scim::ENTERPRISE_USER, 'EnterpriseUser', 'Enterprise User', [
                self::attribute('employeeNumber', 'string', 'Their employee number.'),
                self::attribute('costCenter', 'string', 'Their cost center.'),
                self::attribute('organization', 'string', 'Their organization.'),
                self::attribute('division', 'string', 'Their division.'),
                self::attribute('department', 'string', 'Their department.'),
                self::attribute('manager', 'complex', 'Their manager.', sub: [
                    self::attribute('value', 'string', 'The manager’s id.'),
                    self::attribute('displayName', 'string', 'The manager’s name.', mutability: 'readOnly'),
                ]),
            ]),
        ];
    }

    /**
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    private static function multiValued(string $name, string $description, array $types): array
    {
        return self::attribute($name, 'complex', $description, multi: true, sub: [
            self::attribute('value', 'string', "The {$name} value."),
            self::attribute('display', 'string', 'A name for showing.'),
            self::attribute('type', 'string', 'Its kind.', canonical: $types),
            self::attribute('primary', 'boolean', 'Whether it’s the main one.'),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $sub
     * @param  list<string>  $canonical
     * @return array<string, mixed>
     */
    private static function attribute(
        string $name,
        string $type,
        string $description,
        bool $multi = false,
        bool $required = false,
        string $mutability = 'readWrite',
        string $uniqueness = 'none',
        array $sub = [],
        array $canonical = [],
    ): array {
        return array_filter([
            'name' => $name,
            'type' => $type,
            'multiValued' => $multi,
            'description' => $description,
            'required' => $required,
            'caseExact' => false,
            'mutability' => $mutability,
            'returned' => 'default',
            'uniqueness' => $uniqueness,
            'subAttributes' => $sub ?: null,
            'canonicalValues' => $canonical ?: null,
            'referenceTypes' => $type === 'reference' ? ['uri'] : null,
        ], fn ($v) => $v !== null);
    }
}
