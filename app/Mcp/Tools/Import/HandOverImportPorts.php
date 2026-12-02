<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Import;
use App\Support\Imports\Dokploy\DokployHandoff;
use App\Support\Imports\Imports;

final class HandOverImportPorts extends Tool
{
    public function __construct(private readonly DokployHandoff $handoff) {}

    public function name(): string
    {
        return 'hand_over_import_ports';
    }

    public function title(): string
    {
        return 'Hand ports 80 and 443 from Dokploy to ServerOS';
    }

    public function description(): string
    {
        return 'Once switch_import_domains has switched the domains, hands ports 80 and 443 from Dokploy’s Traefik to the machine’s own ServerOS proxy, as Hand over ports on the import page does. Traefik is asked which domains it serves first, and if any belongs to no moved app, nothing changes. Then Traefik is set not to restart and stopped, and each moved app is deployed again with its domains on ServerOS’s proxy, which gets fresh certificates (an HTTPS domain can fail for a few seconds on its first visit). Apps behind basic auth in Dokploy get the same login. If an app doesn’t take its domains, Dokploy’s Traefik gets the ports back. With back: true, stops ServerOS’s proxy and starts Dokploy’s Traefik again. It runs in the background: follow import.handoff in get_import.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'import' => Schema::integer('The import’s id, as import_from_dokploy returned it.', minimum: 1),
            'back' => Schema::boolean('Hand the ports back to Dokploy’s Traefik instead.'),
        ], ['import']);
    }

    /** It runs a privileged container on the machine, as a command would. */
    public function scope(): string
    {
        return Scopes::COMMANDS;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageSettings;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $context->require(WorkspacePermission::ManageMachines);
        $data = $this->validate($arguments, ['import' => ['required', 'integer', 'min:1'], 'back' => ['sometimes', 'boolean']]);
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($data['import'])->first();
        if ($import === null) {
            throw new ToolError('No import #'.$data['import'].' in this workspace. get_import lists recent ones.');
        }
        $back = (bool) ($data['back'] ?? false);

        try {
            $domains = $back ? [] : $this->handoff->start($import, $context->user);
            $done = $back ? $this->handoff->back($import, $context->user) : null;
        } catch (\RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
        $context->record(match (true) {
            $done === 'cancelled' => 'import.handoff_cancel',
            $back => 'import.handoff_back',
            default => 'import.handoff',
        }, $import->label, $import->machine);

        return [
            'import' => Imports::present($import->refresh()),
            'domains' => $domains,
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'It runs in the background. Follow import.handoff with get_import.',
        ];
    }
}
