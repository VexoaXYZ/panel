<?php

use App\Scim\Scim;
use App\Scim\ScimException;
use App\Scim\ScimFilter;
use App\Scim\ScimPatch;
use App\Scim\ScimPath;

/** @return array<string, mixed> */
function scimSampleUser(): array
{
    return [
        'id' => 'abc',
        'externalId' => 'Ext-1',
        'userName' => 'Ada@Acme.com',
        'name' => ['givenName' => 'Ada', 'familyName' => 'Lovelace'],
        'active' => true,
        'emails' => [
            ['value' => 'ada@home.net', 'type' => 'home'],
            ['value' => 'ada@acme.com', 'type' => 'work', 'primary' => true],
        ],
        Scim::ENTERPRISE_USER => ['department' => 'Engines'],
        'meta' => ['lastModified' => '2026-10-01T00:00:00+00:00'],
    ];
}

function scimMatches(string $filter): bool
{
    return ScimFilter::matches(ScimFilter::parse($filter), scimSampleUser());
}

test('filters match the way SCIM says', function (string $filter, bool $expected) {
    expect(scimMatches($filter))->toBe($expected);
})->with([
    ['userName eq "ada@acme.com"', true],
    ['USERNAME EQ "ADA@ACME.COM"', true],
    ['externalId eq "ext-1"', false],
    ['externalId eq "Ext-1"', true],
    ['name.givenName sw "Ad"', true],
    ['name.familyName co "love"', true],
    ['userName ew "@acme.com"', true],
    ['userName ne "ada@acme.com"', false],
    ['active eq true', true],
    ['active eq false', false],
    ['title pr', false],
    ['emails pr', true],
    ['emails[type eq "work"].value eq "ada@acme.com"', true],
    ['emails[type eq "home"].value eq "ada@acme.com"', false],
    ['emails[type eq "work" and value co "acme"]', true],
    ['emails eq "ada@home.net"', true],
    ['emails.value eq "ada@acme.com"', true],
    ['urn:ietf:params:scim:schemas:core:2.0:User:userName eq "ada@acme.com"', true],
    ['urn:ietf:params:scim:schemas:extension:enterprise:2.0:User:department eq "engines"', true],
    ['userName eq "x" or name.givenName eq "Ada"', true],
    ['userName eq "x" or name.givenName eq "Ada" and active eq false', false],
    ['(userName eq "x" or name.givenName eq "Ada") and active eq true', true],
    ['not (active eq true)', false],
    ['meta.lastModified gt "2026-01-01T00:00:00+00:00"', true],
    ['userName eq "with \\"quotes\\""', false],
]);

test('bad filters say so', function (string $filter) {
    expect(fn () => ScimFilter::parse($filter))->toThrow(fn (ScimException $e) => expect($e->scimType)->toBe('invalidFilter'));
})->with([
    '',
    'userName',
    'userName like "x"',
    'userName eq',
    'userName eq "x" and',
    '(userName eq "x"',
    'userName eq unquoted',
    'userName eq "never closed',
]);

test('the equalities a filter insists on are found, for narrowing queries', function () {
    expect(ScimFilter::equalityOn(ScimFilter::parse('userName eq "a" and externalId eq "b"'), 'externalid'))->toBe('b')
        ->and(ScimFilter::equalityOn(ScimFilter::parse('userName eq "a" or externalId eq "b"'), 'externalId'))->toBeNull()
        ->and(ScimFilter::equalityOn(ScimFilter::parse('not (userName eq "a")'), 'userName'))->toBeNull();
});

test('paths parse, with schemas, sub-attributes and filters', function () {
    $plain = ScimPath::parse('name.givenName');
    $filtered = ScimPath::parse('emails[type eq "work"].value');
    $extension = ScimPath::parse('urn:ietf:params:scim:schemas:extension:enterprise:2.0:User:manager.value');
    $core = ScimPath::parse('urn:ietf:params:scim:schemas:core:2.0:User:active');

    expect([$plain->attr, $plain->sub])->toBe(['name', 'givenName'])
        ->and([$filtered->attr, $filtered->filterSub, $filtered->filter['type']])->toBe(['emails', 'value', 'cmp'])
        ->and([$extension->schema, $extension->attr, $extension->sub])->toBe([Scim::ENTERPRISE_USER, 'manager', 'value'])
        ->and([$core->schema, $core->attr])->toBe([null, 'active'])
        ->and(fn () => ScimPath::parse('emails[type eq "work"'))->toThrow(ScimException::class)
        ->and(fn () => ScimPath::parse('bad name'))->toThrow(ScimException::class);
});

/** @param  array<string, mixed>  ...$operations */
function scimApply(array $resource, array ...$operations): array
{
    return ScimPatch::apply($resource, ['schemas' => [Scim::PATCH], 'Operations' => $operations]);
}

test('patch operations change what they should', function () {
    $user = scimSampleUser();

    expect(scimApply($user, ['op' => 'replace', 'path' => 'name.givenName', 'value' => 'Augusta'])['name'])
        ->toBe(['givenName' => 'Augusta', 'familyName' => 'Lovelace']);
    expect(scimApply($user, ['op' => 'replace', 'path' => 'name', 'value' => ['givenName' => 'A']])['name'])
        ->toBe(['givenName' => 'A', 'familyName' => 'Lovelace']);
    expect(scimApply($user, ['op' => 'replace', 'path' => 'emails[type eq "work"].value', 'value' => 'new@acme.com'])['emails'][1])
        ->toBe(['value' => 'new@acme.com', 'type' => 'work', 'primary' => true]);
    expect(scimApply($user, ['op' => 'remove', 'path' => 'emails[type eq "home"]'])['emails'])
        ->toHaveCount(1);
    expect(scimApply($user, ['op' => 'add', 'path' => 'emails', 'value' => [['value' => 'x@y.com', 'type' => 'other']]])['emails'])
        ->toHaveCount(3);
    expect(scimApply($user, ['op' => 'add', 'path' => 'emails', 'value' => [['value' => 'ADA@home.net', 'primary' => false]]])['emails'])
        ->toHaveCount(2);
    expect(scimApply($user, ['op' => 'remove', 'path' => 'name.familyName'])['name'])->toBe(['givenName' => 'Ada']);
    expect(scimApply($user, ['op' => 'remove', 'path' => 'emails']))->not->toHaveKey('emails');
    expect(scimApply($user, ['op' => 'replace', 'path' => 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User:department', 'value' => 'Maths'])[Scim::ENTERPRISE_USER])
        ->toBe(['department' => 'Maths']);
    expect(scimApply($user, ['op' => 'remove', 'path' => 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User:department']))
        ->not->toHaveKey(Scim::ENTERPRISE_USER);
});

test('patch value objects work without a path, in every shape providers send', function () {
    $user = scimSampleUser();

    $patched = scimApply($user, ['op' => 'replace', 'value' => [
        'active' => false,
        'name.familyName' => 'King',
        'emails[type eq "work"].value' => 'king@acme.com',
        'id' => 'ignored',
        Scim::ENTERPRISE_USER => ['costCenter' => '7'],
        Scim::ENTERPRISE_USER.':division' => 'R&D',
        Scim::USER => ['nickName' => 'Ada'],
    ]]);

    expect($patched['active'])->toBeFalse()
        ->and($patched['id'])->toBe('abc')
        ->and($patched['name']['familyName'])->toBe('King')
        ->and($patched['emails'][1]['value'])->toBe('king@acme.com')
        ->and($patched['nickName'])->toBe('Ada')
        ->and($patched[Scim::ENTERPRISE_USER])->toBe(['department' => 'Engines', 'costCenter' => '7', 'division' => 'R&D']);
});

test('a replace through a filter that matches nothing makes the element', function () {
    $patched = scimApply(['userName' => 'x'], ['op' => 'replace', 'path' => 'emails[type eq "work"].value', 'value' => 'x@acme.com']);

    expect($patched['emails'])->toBe([['type' => 'work', 'value' => 'x@acme.com']]);
});

test('group members are added and removed by value', function () {
    $group = ['displayName' => 'Ops', 'members' => [['value' => 'a'], ['value' => 'b']]];

    expect(scimApply($group, ['op' => 'add', 'path' => 'members', 'value' => [['value' => 'c'], ['value' => 'a']]])['members'])
        ->toBe([['value' => 'a'], ['value' => 'b'], ['value' => 'c']])
        ->and(scimApply($group, ['op' => 'remove', 'path' => 'members[value eq "a"]'])['members'])->toBe([['value' => 'b']])
        ->and(scimApply($group, ['op' => 'remove', 'path' => 'members', 'value' => [['value' => 'b']]])['members'])->toBe([['value' => 'a']])
        ->and(scimApply($group, ['op' => 'replace', 'path' => 'members', 'value' => [['value' => 'z']]])['members'])->toBe([['value' => 'z']])
        ->and(scimApply($group, ['op' => 'remove', 'path' => 'members']))->not->toHaveKey('members')
        ->and(scimApply(['displayName' => 'Empty'], ['op' => 'add', 'path' => 'members', 'value' => [['value' => 'a']]])['members'])->toBe([['value' => 'a']]);
});

test('booleans come as providers send them', function () {
    expect(Scim::bool('False'))->toBeFalse()
        ->and(Scim::bool('TRUE', false))->toBeTrue()
        ->and(Scim::bool(false))->toBeFalse()
        ->and(Scim::bool(null))->toBeTrue()
        ->and(Scim::bool('maybe', false))->toBeFalse();
});
