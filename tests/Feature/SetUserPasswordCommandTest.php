<?php

use App\Models\AccountEvent;
use App\Models\User;
use App\Support\Console\PasswordInput;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

function pipeInNewPassword(string $password): void
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $password);
    rewind($stream);
    app()->instance(PasswordInput::class, new PasswordInput($stream));
}

test('it sets the password of the account, whatever the case of the email', function () {
    $user = User::factory()->create(['email' => 'Sam@Example.com', 'password' => 'the-old-password']);
    pipeInNewPassword('Correct-Horse-9-Battery');

    $this->artisan('user:password', ['email' => ' SAM@example.COM '])
        ->expectsOutputToContain('Sam@Example.com has a new password')
        ->assertExitCode(0);

    $user->refresh();
    expect(Hash::check('Correct-Horse-9-Battery', $user->password))->toBeTrue()
        ->and(Hash::check('the-old-password', $user->password))->toBeFalse()
        ->and($user->password_set_at)->not->toBeNull()
        ->and(AccountEvent::query()->where('user_id', $user->id)->where('event', 'password.command')->exists())->toBeTrue();
});

test('the new password signs in and the old one doesn’t', function () {
    User::factory()->create(['email' => 'sam@example.com', 'password' => 'the-old-password']);
    pipeInNewPassword('Correct-Horse-9-Battery');
    $this->artisan('user:password', ['email' => 'sam@example.com'])->assertExitCode(0);

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'the-old-password']);
    $this->assertGuest();

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'Correct-Horse-9-Battery']);
    $this->assertAuthenticated();
});

test('whoever was signed in with the old password is signed out', function () {
    $user = User::factory()->create(['email' => 'sam@example.com']);
    $token = $user->remember_token;
    pipeInNewPassword('Correct-Horse-9-Battery');

    $this->artisan('user:password', ['email' => 'sam@example.com'])->assertExitCode(0);

    $user->refresh();
    expect($user->sessions_ended_at)->not->toBeNull()
        ->and($user->remember_token)->not->toBe($token);
});

test('two-factor stays as it was', function () {
    $user = User::factory()->withTwoFactor()->create(['email' => 'sam@example.com']);
    pipeInNewPassword('Correct-Horse-9-Battery');

    $this->artisan('user:password', ['email' => 'sam@example.com'])->assertExitCode(0);

    expect($user->fresh()->two_factor_confirmed_at)->not->toBeNull();
});

test('a password the panel would refuse exits 2 and the old one stays', function (string $password) {
    Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());
    $user = User::factory()->create(['email' => 'sam@example.com', 'password' => 'the-old-password']);
    pipeInNewPassword($password);

    $this->artisan('user:password', ['email' => 'sam@example.com'])->assertExitCode(2);

    expect(Hash::check('the-old-password', $user->fresh()->password))->toBeTrue()
        ->and(AccountEvent::query()->where('event', 'password.command')->exists())->toBeFalse();
})->with([
    'nothing piped in' => [''],
    'too short' => ['Short-1a'],
    'longer than 128' => [str_repeat('Aa1-', 40)],
]);

test('an email with no account exits 1', function () {
    pipeInNewPassword('Correct-Horse-9-Battery');

    $this->artisan('user:password', ['email' => 'nobody@example.com'])
        ->expectsOutput('No account uses nobody@example.com.')
        ->assertExitCode(1);
});
