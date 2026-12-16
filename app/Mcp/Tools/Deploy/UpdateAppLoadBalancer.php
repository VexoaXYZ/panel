<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Deploys\LoadBalancing\CloudflareLoadBalancerDriver;
use Illuminate\Validation\ValidationException;

final class UpdateAppLoadBalancer extends Tool
{
    public function __construct(private readonly AppLoadBalancing $lb) {}

    public function name(): string
    {
        return 'update_app_load_balancer';
    }

    public function title(): string
    {
        return 'Configure an app’s load balancer';
    }

    public function description(): string
    {
        return 'Configures and syncs an app’s load balancer driver (entry_proxy, cloudflare, edge_proxy, cloud_lb, external, or an extension driver). For Cloudflare, supports full Load Balancing or automatic free proxied multi-origin DNS fallback and Origin TLS modes.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
            'driver' => Schema::string('Load balancer driver key (entry_proxy, cloudflare, edge_proxy, cloud_lb, external, or extension key).', maxLength: 64),
            'steering' => Schema::string('Cloudflare steering policy.', CloudflareLoadBalancerDriver::STEERING_POLICIES),
            'session_affinity' => Schema::string('Cloudflare session affinity.', CloudflareLoadBalancerDriver::SESSION_AFFINITIES),
            'tls_mode' => Schema::string('Origin TLS mode for multi-entry setups.', CloudflareLoadBalancerDriver::TLS_MODES),
            'edge_nodes' => Schema::array(Schema::integer('Machine id for edge_proxy.'), 'Edge proxy machine ids.', 20),
            'integration_id' => Schema::integer('Connected cloud account id for cloud_lb.', 1),
            'region' => Schema::string('Cloud provider region for cloud_lb.', maxLength: 80),
            'protocol' => Schema::string('Cloud load balancer protocol.', ['http', 'tcp']),
            'force_dns_fallback' => Schema::boolean('Force free proxied multi-origin DNS on Cloudflare.'),
            'clear_origin_ca' => Schema::boolean('Remove stored Origin CA certificate and key.'),
        ], ['machine', 'app', 'driver']);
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
            throw new ToolError("{$app} wasn’t deployed from code, so it has no load balancer settings.");
        }

        $fields = [
            'driver', 'steering', 'session_affinity', 'tls_mode', 'edge_nodes',
            'integration_id', 'region', 'protocol', 'force_dns_fallback', 'clear_origin_ca',
        ];
        $input = array_intersect_key($arguments, array_flip($fields));

        try {
            $this->lb->save($machine, $app, $input, $context->user);
        } catch (ValidationException $e) {
            throw new ToolError(implode(' ', array_map(fn (array $m) => (string) $m[0], $e->errors())));
        }

        $fresh = $machine->fresh() ?? $machine;

        return [
            'machine' => ['id' => $fresh->id, 'name' => $fresh->name],
            'app' => $app,
            'loadBalancer' => AppScaling::props($fresh, $app)['loadBalancer'],
        ];
    }
}
