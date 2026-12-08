<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Present;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Activity;
use App\Models\Machine;
use App\Support\Audit\AuditContext;
use App\Support\Deploys\AppScaling;
use Illuminate\Validation\ValidationException;

final class UpdateAppScaling extends Tool
{
    public function __construct(private readonly AppScaling $scaling) {}

    public function name(): string
    {
        return 'update_app_scaling';
    }

    public function title(): string
    {
        return 'Update an app’s scaling settings';
    }

    public function description(): string
    {
        return 'Configures manual or automatic horizontal scaling for an app, including copy limits, CPU/memory/RPS/p95 targets, cooldowns, max step size, secondary project machines, coordinated rollouts, shared storage confirmation, and stateless Compose service scaling.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
            'mode' => Schema::string('Scaling mode.', AppScaling::MODES),
            'replicas' => Schema::integer('Desired copies when mode is manual.', 1, AppScaling::MAX),
            'min' => Schema::integer('Minimum copies when mode is auto.', 1, AppScaling::MAX),
            'max' => Schema::integer('Maximum copies when mode is auto.', 1, AppScaling::MAX),
            'cpu_target' => Schema::integer('Target CPU % per copy (20 to 95).', AppScaling::MIN_TARGET, AppScaling::MAX_TARGET),
            'memory_target' => Schema::integer('Optional target memory % per copy (30 to 95).', AppScaling::MIN_MEMORY_TARGET, AppScaling::MAX_MEMORY_TARGET),
            'rps_target' => Schema::integer('Optional target requests per second per copy.', AppScaling::MIN_RPS_TARGET, AppScaling::MAX_RPS_TARGET),
            'p95_target_ms' => Schema::integer('Optional target p95 latency in milliseconds.', AppScaling::MIN_P95_TARGET_MS, AppScaling::MAX_P95_TARGET_MS),
            'up_cooldown_secs' => Schema::integer('Cooldown seconds after scaling up.', AppScaling::MIN_UP_COOLDOWN, AppScaling::MAX_UP_COOLDOWN),
            'down_cooldown_secs' => Schema::integer('Cooldown seconds before scaling down.', AppScaling::MIN_DOWN_COOLDOWN, AppScaling::MAX_DOWN_COOLDOWN),
            'max_step' => Schema::integer('Most copies added in a single scale-up step.', AppScaling::MIN_STEP, AppScaling::MAX_STEP),
            'coordinated_rollout' => Schema::boolean('Stage new releases on every machine before switching traffic.'),
            'shared_storage' => Schema::boolean('Confirm read-write volumes use shared external storage across copies.'),
            'compose_service' => Schema::string('Stateless service name to scale in a Compose app.', maxLength: 63),
            'nodes' => Schema::array(Schema::integer('Machine id on the app’s project network.'), 'Secondary machines that may run copies of this app.', AppScaling::MAX),
            'wait' => Deploys::waitSchema(),
        ], ['machine', 'app', 'mode']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $args = $this->validate($arguments, [
            'machine' => ['required', Deploys::reference()],
            'app' => ['required', Deploys::reference()],
            'wait' => Deploys::waitRules(),
        ]);
        $machine = $context->machine($args['machine']);
        $app = Deploys::appName($context, $machine, $args['app']);
        if (AppVersionController::lastDeployOf($machine, $app) === null) {
            throw new ToolError("{$app} wasn’t deployed from code, so it can’t be scaled here.");
        }

        $fields = [
            'mode', 'replicas', 'min', 'max', 'cpu_target', 'memory_target', 'rps_target',
            'p95_target_ms', 'up_cooldown_secs', 'down_cooldown_secs', 'max_step',
            'coordinated_rollout', 'shared_storage', 'compose_service', 'nodes',
        ];
        $input = array_intersect_key($arguments, array_flip($fields));
        $before = AppScaling::setting($machine, $app);

        try {
            $changed = $this->scaling->change($machine, $app, $input, $context->user);
        } catch (ValidationException $e) {
            throw new ToolError(implode(' ', array_map(fn (array $m) => (string) $m[0], $e->errors())));
        }

        $after = $changed['setting'];
        $job = $changed['job'];
        if ($job !== null) {
            $job = $context->waitForJob($job, (int) ($args['wait'] ?? 0));
        }

        $same = $before['mode'] === $after['mode'] && $before === $after;
        if ($same && $job === null) {
            AuditContext::nothingChanged();
        } else {
            $nodes = $after['nodes'] === [] ? [] : ['nodes' => Machine::query()->whereKey($after['nodes'])->orderBy('name')->pluck('name')->all()];
            Activity::record($context->workspace, 'app.scaling', $app, $machine, $context->user, match ($after['mode']) {
                'manual' => ['mode' => 'manual', 'replicas' => $after['replicas'], ...$nodes],
                'auto' => ['mode' => 'auto', 'min' => $after['min'], 'max' => $after['max'], 'cpu_target' => $after['cpuTarget'], ...$nodes],
                default => ['mode' => 'off'],
            });
        }

        $fresh = $machine->fresh() ?? $machine;

        return [
            'machine' => ['id' => $fresh->id, 'name' => $fresh->name],
            'app' => $app,
            'jobId' => $job?->id,
            'job' => $job === null ? null : Present::job($job, 20),
            'scaling' => AppScaling::props($fresh, $app),
        ];
    }
}
