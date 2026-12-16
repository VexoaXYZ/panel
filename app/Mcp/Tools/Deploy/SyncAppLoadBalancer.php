<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Activity;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use RuntimeException;

final class SyncAppLoadBalancer extends Tool
{
    public function __construct(private readonly AppLoadBalancing $lb) {}

    public function name(): string
    {
        return 'sync_app_load_balancer';
    }

    public function title(): string
    {
        return 'Sync an app’s load balancer';
    }

    public function description(): string
    {
        return 'Reconciles an app’s configured load balancer with its current live origins, replica weights, and health check settings.';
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
            throw new ToolError("{$app} wasn’t deployed from code, so it has no load balancer.");
        }

        try {
            $row = $this->lb->sync($machine, $app, $context->user);
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }

        Activity::record($context->workspace, 'app.load_balancer', $app, $machine, $context->user, [
            'driver' => $row->driver,
            'mode' => $row->mode,
            'state' => $row->state,
        ]);

        $fresh = $machine->fresh() ?? $machine;

        return [
            'machine' => ['id' => $fresh->id, 'name' => $fresh->name],
            'app' => $app,
            'loadBalancer' => AppScaling::props($fresh, $app)['loadBalancer'],
        ];
    }
}
