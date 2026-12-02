<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\Deploys\AppScaling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * An app's Scaling tab: how many copies it runs, by hand or on its own,
 * and the log of every scaling decision.
 */
class AppScalingController extends Controller
{
    #[NotAudited('Shows an app’s scaling and its log; nothing changes')]
    public function show(Workspace $workspace, Machine $machine, string $service): JsonResponse
    {
        Gate::authorize('view', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        return response()->json(AppScaling::props($machine, $service));
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Machine $machine, string $service, AppScaling $scaling): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        $before = AppScaling::setting($machine, $service);
        $changed = $scaling->change($machine, $service, $request->only(['mode', 'replicas', 'min', 'max', 'cpu_target', 'nodes']), $request->user());
        $after = $changed['setting'];
        $sorted = fn (array $ids) => collect($ids)->sort()->values()->all();
        $same = $before['mode'] === $after['mode'] && $sorted($before['nodes']) === $sorted($after['nodes']) && match ($after['mode']) {
            'manual' => $before['replicas'] === $after['replicas'],
            'auto' => [$before['min'], $before['max'], $before['cpuTarget']] === [$after['min'], $after['max'], $after['cpuTarget']],
            default => true,
        };
        if ($same && $changed['job'] === null) {
            AuditContext::nothingChanged();
        } else {
            // The other machines it may run on, by name.
            $nodes = $after['nodes'] === [] ? [] : ['nodes' => Machine::query()->whereKey($after['nodes'])->orderBy('name')->pluck('name')->all()];
            Activity::record($workspace, 'app.scaling', $service, $machine, meta: match ($after['mode']) {
                'manual' => ['mode' => 'manual', 'replicas' => $after['replicas'], ...$nodes],
                'auto' => ['mode' => 'auto', 'min' => $after['min'], 'max' => $after['max'], 'cpu_target' => $after['cpuTarget'], ...$nodes],
                default => ['mode' => 'off'],
            });
        }

        return response()->json([...AppScaling::props($machine->fresh() ?? $machine, $service), 'jobId' => $changed['job']?->id]);
    }
}
