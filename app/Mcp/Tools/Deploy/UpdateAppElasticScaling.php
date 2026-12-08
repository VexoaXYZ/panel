<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\ElasticNodes;
use Illuminate\Validation\ValidationException;

final class UpdateAppElasticScaling extends Tool
{
    public function __construct(private readonly ElasticNodes $elastic) {}

    public function name(): string
    {
        return 'update_app_elastic_scaling';
    }

    public function title(): string
    {
        return 'Configure automatic cloud workers for an app';
    }

    public function description(): string
    {
        return 'Configures elastic cloud-server auto-provisioning (Hetzner, DigitalOcean, Vultr, AWS) for a scaled app, including region, server size, warm standby min_nodes, hard max_nodes ceiling, idle teardown minutes, and optional hourly spend cap.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
            'enabled' => Schema::boolean('Enable or disable automatic cloud worker provisioning.'),
            'integration_id' => Schema::integer('Connected cloud account id.', 1),
            'location' => Schema::string('Provider region or location code (e.g. fsn1, nyc3, eu-west-2).', maxLength: 80),
            'server_type' => Schema::string('Provider server size or instance type (e.g. cx22, s-2vcpu-4gb, t3.small).', maxLength: 80),
            'image' => Schema::string('Optional OS image id (blank picks Ubuntu automatically).', maxLength: 120),
            'min_nodes' => Schema::integer('Warm standby cloud workers to keep ready.', 0, ElasticNodes::MAX_NODES),
            'max_nodes' => Schema::integer('Maximum cloud workers allowed for this app.', 1, ElasticNodes::MAX_NODES),
            'idle_minutes' => Schema::integer('Idle minutes with zero copies before draining and deleting a worker.', ElasticNodes::MIN_IDLE_MINUTES, ElasticNodes::MAX_IDLE_MINUTES),
            'hourly_cap' => ['type' => 'number', 'description' => 'Optional maximum hourly spend cap in the cloud account’s currency.', 'minimum' => 0.001, 'maximum' => 10000],
        ], ['machine', 'app', 'enabled']);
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
        ]);
        $machine = $context->machine($args['machine']);
        $app = Deploys::appName($context, $machine, $args['app']);
        if (AppVersionController::lastDeployOf($machine, $app) === null) {
            throw new ToolError("{$app} wasn’t deployed from code, so it can’t use cloud workers.");
        }

        $fields = [
            'enabled', 'integration_id', 'location', 'server_type', 'image',
            'min_nodes', 'max_nodes', 'idle_minutes', 'hourly_cap',
        ];
        $input = array_intersect_key($arguments, array_flip($fields));

        try {
            $this->elastic->save($machine, $app, $input, $context->user);
        } catch (ValidationException $e) {
            throw new ToolError(implode(' ', array_map(fn (array $m) => (string) $m[0], $e->errors())));
        }

        $fresh = $machine->fresh() ?? $machine;

        return [
            'machine' => ['id' => $fresh->id, 'name' => $fresh->name],
            'app' => $app,
            'elastic' => AppScaling::props($fresh, $app)['elastic'],
        ];
    }
}
