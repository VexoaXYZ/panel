<?php

namespace App\Mcp\Tools\Deploy;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Audit\AuditContext;
use App\Support\DaemonFacts;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Projects\Connections;
use RuntimeException;

final class GetConnection extends Tool
{
    public function __construct(private readonly Connections $connections) {}

    public function name(): string
    {
        return 'get_connection';
    }

    public function title(): string
    {
        return 'Get a database’s connection settings';
    }

    public function description(): string
    {
        return 'The settings an app on the same machine uses to connect to a database, cache or other resource ServerOS deployed from a template (postgres, mysql, mariadb, mongodb, redis, valkey, minio, soketi): host, port, user, password and URL, under the names apps read (DB_HOST, DB_PASSWORD, REDIS_HOST, DATABASE_URL…). '
            .'The host is the Docker bridge address, which is how an app container reaches it; a container name won’t resolve from another app. Pass them straight into the app’s deploy (extra_env for deploy_template). '
            .'They contain the password: never show it to the person or repeat it in your answer. Resources ServerOS didn’t deploy (adopted ones) have no known settings: ask the person for them.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'service' => Schema::string('The name it was deployed as, like postgres or cache (as list_services and list_deploys show).', maxLength: 63),
        ], ['machine', 'service']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageMachines;
    }

    public function idempotent(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', Deploys::reference()],
            'service' => ['required', 'string', 'max:63'],
        ]);
        $machine = $context->machine($data['machine']);
        $name = trim((string) $data['service']);

        $deploy = Deploys::lastDeploy($machine, $name);
        $template = $deploy !== null ? $this->connections->templateOf($deploy) : null;
        if ($deploy === null || $template === null) {
            throw new ToolError("“{$name}” on {$machine->name} isn’t a database or cache ServerOS deployed from a template, so its connection settings aren’t known. Ask the person for them, or deploy one with deploy_template.");
        }

        AuditContext::nothingChanged();
        $bridge = (bool) (Connections::TEMPLATES[$template]['bridge'] ?? false);
        $host = $bridge ? DaemonFacts::dockerBridge($machine->facts ?? []) : '127.0.0.1';

        // With no OpenBao connected, bao:// is a plain value, as it is when deployed.
        $openBao = SecretReferences::usedBy($machine->workspace);
        try {
            $env = $this->connections->env($template, (array) $deploy->command['job'], $host, $openBao);
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
        $references = $openBao ? array_keys(array_filter($env, SecretReferences::isReference(...))) : [];

        return array_filter([
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'service' => $name,
            'template' => $template,
            'host' => $host,
            'env' => $env,
            'note' => $bridge
                ? 'For apps on this machine. Give these to the app as they are; never show the password.'
                : 'It only listens on the machine itself, so apps in containers can’t reach it at 127.0.0.1. Tell the person.',
            // A reference is passed on as it is: the app's machine fetches the value when it deploys, and ServerOS never sees it.
            'secretReferences' => $references === [] ? null : [
                'settings' => $references,
                'note' => 'These point at a secret in the workspace’s OpenBao (bao://mount/secret#key), not a value. Give them to the app as they are: its machine fetches the value when it deploys. A connection URL built from one is left out, since ServerOS never has the value to put in it.',
            ],
        ], fn (mixed $value) => $value !== null);
    }
}
