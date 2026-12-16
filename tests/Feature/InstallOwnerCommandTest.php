<?php

use App\Models\User;
use App\Models\Workspace;
use App\Support\Console\PasswordInput;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Install\Installer;
use App\Support\Install\SetupCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

function selfHostedForOwnerCommand(): void
{
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
}

function pipeInPassword(string $password): void
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $password);
    rewind($stream);
    app()->instance(PasswordInput::class, new PasswordInput($stream));
}

test('it makes the owner and their first workspace, and the web installer is finished', function () {
    selfHostedForOwnerCommand();
    app(SetupCode::class)->current();
    pipeInPassword('Correct-Horse-9-Battery');

    $this->artisan('install:owner', ['--email' => ' Sam@Example.com ', '--name' => 'Sam Rivers'])
        ->expectsOutputToContain('sam@example.com owns this install.')
        ->assertExitCode(0);

    $user = User::query()->sole();
    $workspace = Workspace::query()->sole();
    expect($user->email)->toBe('sam@example.com')
        ->and($user->name)->toBe('Sam Rivers')
        ->and(Hash::check('Correct-Horse-9-Battery', $user->password))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->password_set_at)->not->toBeNull()
        ->and($workspace->owner_id)->toBe($user->id)
        ->and($workspace->slug)->toBe('sam-rivers')
        ->and($workspace->members()->whereKey($user->id)->first()?->pivot->role)->toBe('owner')
        ->and(app(Installer::class)->isSetUp())->toBeTrue()
        ->and(app(SetupCode::class)->pending())->toBeFalse();
});

test('the owner can sign in with that password straight away', function () {
    selfHostedForOwnerCommand();
    pipeInPassword('Correct-Horse-9-Battery');
    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(0);

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'Correct-Horse-9-Battery'])->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs(User::query()->sole());
});

test('--workspace names the first workspace', function () {
    selfHostedForOwnerCommand();
    pipeInPassword('Correct-Horse-9-Battery');

    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers', '--workspace' => 'Acme Hosting'])
        ->assertExitCode(0);

    expect(Workspace::query()->sole())->name->toBe('Acme Hosting')->slug->toBe('acme-hosting');
});

test('the line ending echo adds is not part of the password', function () {
    selfHostedForOwnerCommand();
    pipeInPassword("Correct-Horse-9-Battery\n");

    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(0);

    expect(Hash::check('Correct-Horse-9-Battery', User::query()->sole()->password))->toBeTrue();
});

test('a password the panel would refuse exits 2 and makes nobody', function (string $password) {
    selfHostedForOwnerCommand();
    Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());
    pipeInPassword($password);

    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(2);

    expect(User::query()->count())->toBe(0)
        ->and(Workspace::query()->count())->toBe(0)
        ->and(app(Installer::class)->isSetUp())->toBeFalse();
})->with([
    'nothing piped in' => [''],
    'too short' => ['Short-1a'],
    'no symbol or number' => ['onlylowercaseletters'],
    'longer than 128' => [str_repeat('Aa1-', 40)],
]);

test('an install with an owner exits 3 and changes nothing', function () {
    selfHostedForOwnerCommand();
    $owner = User::factory()->create(['email' => 'first@example.com']);
    $before = $owner->password;
    pipeInPassword('Correct-Horse-9-Battery');

    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(3);
    $this->artisan('install:owner', ['--email' => 'first@example.com', '--name' => 'First'])->assertExitCode(3);

    expect(User::query()->count())->toBe(1)
        ->and($owner->fresh()->password)->toBe($before);
});

test('running it a second time exits 3', function () {
    selfHostedForOwnerCommand();
    pipeInPassword('Correct-Horse-9-Battery');
    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(0);

    pipeInPassword('Another-Horse-9-Battery');
    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(3);

    expect(Hash::check('Correct-Horse-9-Battery', User::query()->sole()->password))->toBeTrue();
});

test('a missing or bad email or name exits 1, not 2', function (array $options) {
    selfHostedForOwnerCommand();
    pipeInPassword('Correct-Horse-9-Battery');

    $this->artisan('install:owner', $options)->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
})->with([
    'no email' => [['--name' => 'Sam Rivers']],
    'no name' => [['--email' => 'sam@example.com']],
    'not an email' => [['--email' => 'sam', '--name' => 'Sam Rivers']],
    'a web address for a name' => [['--email' => 'sam@example.com', '--name' => 'www.example.com']],
]);

test('serveros.com is never set up this way', function () {
    pipeInPassword('Correct-Horse-9-Battery');

    $this->artisan('install:owner', ['--email' => 'sam@example.com', '--name' => 'Sam Rivers'])->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});
