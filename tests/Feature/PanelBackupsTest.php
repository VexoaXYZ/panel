<?php

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Updates\PanelBackups;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('serveros.install.docker', true);
});

function backupsPanel(): void
{
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
}

function backupsUrl(Workspace $workspace, string $path = 'panel-backups'): string
{
    return $workspace->url().'/settings/'.$path;
}

test('an install keeps backing up at 03:17 every night, keeping 14, until someone changes it', function () {
    expect(PanelBackups::settings())->toBe(['frequency' => 'daily', 'time' => '03:17', 'weekday' => 0, 'keep' => 14]);

    $this->artisan('panel:backup-schedule')->expectsOutput('17 3 * 14')->assertSuccessful();
});

test('the install’s first account sees the backup schedule; an admin of the workspace doesn’t, and can’t change it', function () {
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->get(backupsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups', null));
    $this->actingAs($workspace->owner)->put(backupsUrl($workspace), ['frequency' => 'daily', 'time' => '01:00', 'keep' => 3])->assertNotFound();

    backupsPanel();
    $this->actingAs($workspace->owner)->get(backupsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelBackups.frequency', 'daily')
            ->where('panelBackups.time', '03:17')
            ->where('panelBackups.keep', 14));

    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $this->actingAs($admin)->get(backupsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups', null));
    $this->actingAs($admin)->put(backupsUrl($workspace), ['frequency' => 'daily', 'time' => '01:00', 'keep' => 3])->assertNotFound();

    config()->set('serveros.install.docker', false);
    $this->actingAs($workspace->owner)->get(backupsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups', null));
    $this->actingAs($workspace->owner)->put(backupsUrl($workspace), ['frequency' => 'daily', 'time' => '01:00', 'keep' => 3])->assertNotFound();

    expect(PanelBackups::settings()['time'])->toBe('03:17');
});

test('choosing a weekly backup tells the server, and says so in Activity', function () {
    backupsPanel();
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)
        ->put(backupsUrl($workspace), ['frequency' => 'weekly', 'weekday' => 0, 'time' => '22:05', 'keep' => 30])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(PanelBackups::settings())->toBe(['frequency' => 'weekly', 'time' => '22:05', 'weekday' => 0, 'keep' => 30]);
    $this->artisan('panel:backup-schedule')->expectsOutput('5 22 0 30')->assertSuccessful();
    expect(ActivityLine::sentence(Activity::query()->where('action', 'panel.backups')->sole()))
        ->toBe("{$workspace->owner->name} changed the backup schedule of ServerOS");

    $this->actingAs($workspace->owner)
        ->put(backupsUrl($workspace), ['frequency' => 'daily', 'weekday' => 3, 'time' => '00:00', 'keep' => 1])
        ->assertSessionHasNoErrors();
    $this->artisan('panel:backup-schedule')->expectsOutput('0 0 * 1')->assertSuccessful();

    $this->actingAs($workspace->owner)
        ->put(backupsUrl($workspace), ['frequency' => 'daily', 'time' => '00:00', 'keep' => 1])
        ->assertSessionHasNoErrors();
    expect(Activity::query()->where('action', 'panel.backups')->count())->toBe(2);
});

test('a schedule the server can’t run is refused', function (array $input, string $field) {
    backupsPanel();
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)
        ->put(backupsUrl($workspace), $input + ['frequency' => 'daily', 'time' => '03:17', 'keep' => 14])
        ->assertSessionHasErrors($field);

    $this->artisan('panel:backup-schedule')->expectsOutput('17 3 * 14')->assertSuccessful();
    expect(Activity::query()->where('action', 'panel.backups')->exists())->toBeFalse();
})->with([
    'a time without two digits' => [['time' => '3:17'], 'time'],
    'past midnight' => [['time' => '24:00'], 'time'],
    'with seconds' => [['time' => '03:17:00'], 'time'],
    'words' => [['time' => '3am'], 'time'],
    'keeping none' => [['keep' => 0], 'keep'],
    'keeping over a year' => [['keep' => 366], 'keep'],
    'an hourly schedule' => [['frequency' => 'hourly'], 'frequency'],
    'weekly with no day' => [['frequency' => 'weekly'], 'weekday'],
    'a day past Saturday' => [['frequency' => 'weekly', 'weekday' => 7], 'weekday'],
]);
