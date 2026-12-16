<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Deploys\AppScaling;

final class GetAppScaling extends Tool
{
    public function name(): string
    {
        return 'get_app_scaling';
    }

    public function title(): string
    {
        return 'Get an app’s scaling, load balancer, and cloud workers';
    }

    public function description(): string
    {
        return 'Returns how an app is scaled (off, manual, or automatic), its running copies across machines, CPU/memory/RPS/p95 usage, load balancer driver and live origins, elastic cloud workers pool, and recent scaling log entries.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
        ], ['machine', 'app']);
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
            throw new ToolError("{$app} wasn’t deployed from code, so it has no scaling settings.");
        }

        return [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'app' => $app,
            'scaling' => AppScaling::props($machine, $app),
        ];
    }
}
