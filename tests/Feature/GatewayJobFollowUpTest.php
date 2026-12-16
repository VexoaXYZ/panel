<?php

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** @return array{0: Machine, 1: DaemonJob} */
function followUpJob(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();
    // A job with a follow-up the panel queues once the machine says it worked.
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec', 'service' => 'docker:shop',
        'state' => 'running', 'command' => ['job' => ['type' => 'service_exec']], 'then' => ['kind' => 'discover', 'job' => ['type' => 'discover'], 'service' => null],
    ]);

    return [$machine, $job];
}

test('a finished job’s follow-up goes out when the whole report is taken', function () {
    [$machine, $job] = followUpJob();

    $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [
        ['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded']],
    ]])->assertOk();

    expect($job->fresh()?->then)->toBeNull()
        ->and(DaemonJob::query()->where('kind', 'discover')->count())->toBe(1);
});

test('a finished job’s follow-up still goes out when something later in the same report is refused', function () {
    [$machine, $job] = followUpJob();

    // The job is saved as done before the inventory is refused, and the machine doesn't send a report the panel turned down
    // again: what follows the job has to go now, or it never does.
    $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [
        ['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded']],
        ['v' => 1, 'kind' => 'inventory', 'payload' => ['services' => 'not a list']],
    ]])->assertUnprocessable();

    expect($job->fresh()?->state)->toBe('succeeded')
        ->and($job->fresh()?->then)->toBeNull()
        ->and(DaemonJob::query()->where('kind', 'discover')->count())->toBe(1);
});
