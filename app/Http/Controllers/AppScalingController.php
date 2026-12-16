<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\AppElasticNode;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\ElasticNodes;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Integrations\IntegrationFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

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
        $changed = $scaling->change($machine, $service, $request->only([
            'mode',
            'replicas',
            'min',
            'max',
            'cpu_target',
            'memory_target',
            'rps_target',
            'p95_target_ms',
            'up_cooldown_secs',
            'down_cooldown_secs',
            'max_step',
            'coordinated_rollout',
            'shared_storage',
            'compose_service',
            'nodes',
        ]), $request->user());
        $after = $changed['setting'];
        $sorted = fn (array $ids) => collect($ids)->sort()->values()->all();
        $same = $before['mode'] === $after['mode']
            && $sorted($before['nodes']) === $sorted($after['nodes'])
            && $before['coordinatedRollout'] === $after['coordinatedRollout']
            && $before['sharedStorage'] === $after['sharedStorage']
            && $before['composeService'] === $after['composeService']
            && $before['upCooldownSecs'] === $after['upCooldownSecs']
            && $before['downCooldownSecs'] === $after['downCooldownSecs']
            && $before['maxStep'] === $after['maxStep']
            && match ($after['mode']) {
                'manual' => $before['replicas'] === $after['replicas'],
                'auto' => [$before['min'], $before['max'], $before['cpuTarget'], $before['memoryTarget'], $before['rpsTarget'], $before['p95TargetMs']]
                    === [$after['min'], $after['max'], $after['cpuTarget'], $after['memoryTarget'], $after['rpsTarget'], $after['p95TargetMs']],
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

    #[Audited]
    public function updateLoadBalancer(Request $request, Workspace $workspace, Machine $machine, string $service, AppLoadBalancing $lb): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        $lb->save($machine, $service, $request->only([
            'driver',
            'steering',
            'session_affinity',
            'tls_mode',
            'edge_nodes',
            'integration_id',
            'region',
            'protocol',
            'force_dns_fallback',
            'origin_ca_cert',
            'origin_ca_key',
            'clear_origin_ca',
        ]), $request->user());

        return response()->json(AppScaling::props($machine->fresh() ?? $machine, $service));
    }

    #[Audited]
    public function syncLoadBalancer(Request $request, Workspace $workspace, Machine $machine, string $service, AppLoadBalancing $lb): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        $row = $lb->sync($machine, $service, $request->user());
        Activity::record($workspace, 'app.load_balancer', $service, $machine, $request->user(), [
            'driver' => $row->driver,
            'mode' => $row->mode,
            'state' => $row->state,
        ]);

        return response()->json(AppScaling::props($machine->fresh() ?? $machine, $service));
    }

    #[Audited]
    public function updateElastic(Request $request, Workspace $workspace, Machine $machine, string $service, ElasticNodes $elastic): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        $elastic->save($machine, $service, $request->only([
            'enabled',
            'integration_id',
            'location',
            'server_type',
            'image',
            'min_nodes',
            'max_nodes',
            'idle_minutes',
            'hourly_cap',
        ]), $request->user());

        return response()->json(AppScaling::props($machine->fresh() ?? $machine, $service));
    }

    #[Audited]
    public function provisionElastic(Request $request, Workspace $workspace, Machine $machine, string $service, ElasticNodes $elastic): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        $result = $elastic->provision($machine, $service, $request->user(), 'manual');
        if (! $result['created']) {
            throw ValidationException::withMessages(['elastic' => $result['reason'] ?? __('Couldn’t start a cloud worker right now.')]);
        }

        return response()->json(AppScaling::props($machine->fresh() ?? $machine, $service), 201);
    }

    #[Audited]
    public function terminateElastic(Request $request, Workspace $workspace, Machine $machine, string $service, AppElasticNode $elasticNode, ElasticNodes $elastic): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_unless($elasticNode->machine_id === $machine->id && $elasticNode->service === $service, 404);

        $elastic->terminate($elasticNode, $request->user(), 'manual');

        return response()->json(AppScaling::props($machine->fresh() ?? $machine, $service));
    }

    #[NotAudited('Lists cloud provider regions, server types, and OS images; nothing changes')]
    public function elasticOptions(Workspace $workspace, Machine $machine, string $service, Integration $integration, ElasticNodes $elastic): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id && $integration->workspace_id === $workspace->id, 404);
        abort_if(AppVersionController::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        try {
            return response()->json($elastic->options($integration))->header('Cache-Control', 'no-store');
        } catch (IntegrationFailed $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
