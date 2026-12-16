<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\AppElasticNode;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\ElasticNodes;

final class RemoveElasticWorker extends Tool
{
    public function __construct(private readonly ElasticNodes $elastic) {}

    public function name(): string
    {
        return 'remove_elastic_worker';
    }

    public function title(): string
    {
        return 'Drain and delete an elastic cloud worker server';
    }

    public function description(): string
    {
        return 'Drains any running copies off an app’s elastic cloud worker server and deletes the cloud VM at the provider. Ask the person before calling: deleting the server cannot be undone.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
            'worker' => Schema::integer('The elastic worker id (as get_app_scaling shows in elastic.nodes).', 1),
        ], ['machine', 'app', 'worker']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $args = $this->validate($arguments, [
            'machine' => ['required', Deploys::reference()],
            'app' => ['required', Deploys::reference()],
            'worker' => ['required', 'integer', 'min:1'],
        ]);
        $machine = $context->machine($args['machine']);
        $app = Deploys::appName($context, $machine, $args['app']);
        if (AppVersionController::lastDeployOf($machine, $app) === null) {
            throw new ToolError("{$app} wasn’t deployed from code.");
        }

        $row = AppElasticNode::query()
            ->where('machine_id', $machine->id)
            ->where('service', $app)
            ->find((int) $args['worker']);

        if ($row === null) {
            throw new ToolError("No elastic cloud worker #{$args['worker']} belongs to {$app}.");
        }

        $deletedNow = $this->elastic->terminate($row, $context->user, 'mcp');
        $fresh = $machine->fresh() ?? $machine;

        return [
            'machine' => ['id' => $fresh->id, 'name' => $fresh->name],
            'app' => $app,
            'workerId' => $row->id,
            'deletedNow' => $deletedNow,
            'state' => $row->refresh()->state,
            'elastic' => AppScaling::props($fresh, $app)['elastic'],
        ];
    }
}
