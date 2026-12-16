<?php

namespace App\Support\Fixes;

use App\Models\Machine;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\Workflows\AgentAccess;
use App\Support\Workflows\WorkflowSteps;
use Illuminate\Support\Collection;

final class FixActions
{
    public const TYPES = [
        'restart' => 'Restart a managed service',
        'start' => 'Start a stopped managed service',
        'stop' => 'Stop a managed service',
        'reload' => 'Reload a managed service’s configuration',
        'repair' => 'Recreate a managed service from how ServerOS deployed it',
        'command' => 'Run a shell command inside a managed container',
        'workflow' => 'Run a workflow people allowed for agents',
    ];

    public const MAX_STEPS = 4;

    public const MAX_COMMAND = 500;

    /** @return list<array{type: string, service: string, service_name: string, command?: string, workflow?: int, why: string}> */
    public static function clean(mixed $steps, Machine $machine): array
    {
        $services = collect(is_array($machine->inventory['services'] ?? null) ? $machine->inventory['services'] : [])
            ->filter(fn ($s) => is_array($s) && is_string($s['key'] ?? null))
            ->keyBy('key');
        $workflows = null;

        $out = [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            if (! is_array($step) || count($out) >= self::MAX_STEPS) {
                continue;
            }
            $type = (string) ($step['type'] ?? '');
            if ($type === 'workflow') {
                $workflows ??= self::workflows($machine->workspace);
                $workflow = $workflows->get((int) ($step['workflow'] ?? 0));
                if ($workflow !== null) {
                    $out[] = [
                        'type' => 'workflow',
                        'service' => '',
                        'service_name' => $workflow->name,
                        'workflow' => $workflow->id,
                        'why' => mb_substr(trim((string) ($step['why'] ?? '')), 0, 400),
                    ];
                }

                continue;
            }
            $key = (string) ($step['service'] ?? '');
            $service = $services->get($key);
            if (! isset(self::TYPES[$type]) || $service === null || ($service['details']['managed'] ?? null) !== 'true') {
                continue;
            }
            $clean = [
                'type' => $type,
                'service' => $key,
                'service_name' => (string) ($service['name'] ?? $key),
                'why' => mb_substr(trim((string) ($step['why'] ?? '')), 0, 400),
            ];
            if ($type === 'command') {
                $command = trim((string) ($step['command'] ?? ''));
                if (! str_starts_with($key, 'docker:') || $command === '' || mb_strlen($command) > self::MAX_COMMAND) {
                    continue;
                }
                $clean['command'] = $command;
            }
            $out[] = $clean;
        }

        return $out;
    }

    /**
     * The workflows the agent may propose: ones people opened to agents, ready to run.
     *
     * @return Collection<int, Workflow>
     */
    public static function workflows(Workspace $workspace): Collection
    {
        return $workspace->workflows()->where('internal', false)->where('agent_access', '!=', AgentAccess::OFF)->orderBy('name')->limit(30)->get()
            ->filter(fn (Workflow $w) => AgentAccess::of($w) !== AgentAccess::OFF && WorkflowSteps::problems(WorkflowSteps::clean($w->graph), $workspace) === [])
            ->keyBy('id');
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function job(array $step): array
    {
        return match ($step['type']) {
            'command' => ['service_exec', ['type' => 'service_exec', 'service' => $step['service'], 'command' => $step['command'], 'timeout_secs' => 300]],
            'repair' => ['service_repair', ['type' => 'service_repair', 'service' => $step['service']]],
            default => ['service_action', ['type' => 'service_action', 'service' => $step['service'], 'action' => $step['type']]],
        };
    }
}
