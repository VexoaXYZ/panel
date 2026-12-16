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

final class ProvisionElasticWorker extends Tool
{
    public function __construct(private readonly ElasticNodes $elastic) {}

    public function name(): string
    {
        return 'provision_elastic_worker';
    }

    public function title(): string
    {
        return 'Provision a cloud worker server for an app';
    }

    public function description(): string
    {
        return 'Creates one new cloud worker server using the app’s saved elastic scaling configuration (enforcing max_nodes and hourly_cap). Check with the person first: this creates a billed cloud server.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
        ], ['machine', 'app']);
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
            throw new ToolError("{$app} wasn’t deployed from code.");
        }

        $result = $this->elastic->provision($machine, $app, $context->user, 'mcp');
        if (! $result['created']) {
            throw new ToolError($result['reason'] ?? 'Couldn’t start a cloud worker right now.');
        }

        $fresh = $machine->fresh() ?? $machine;

        return [
            'machine' => ['id' => $fresh->id, 'name' => $fresh->name],
            'app' => $app,
            'worker' => $result['node']?->only(['id', 'name', 'server_id', 'location', 'server_type', 'state']),
            'elastic' => AppScaling::props($fresh, $app)['elastic'],
        ];
    }
}
