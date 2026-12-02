<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Imports;

final class ImportFromDokploy extends Tool
{
    public function name(): string
    {
        return 'import_from_dokploy';
    }

    public function title(): string
    {
        return 'Import from Dokploy';
    }

    public function description(): string
    {
        return 'Reads a Dokploy install through its API, as Import from Dokploy on the Projects page does: every project, environment and service, with their domains, env and mounts. It only reads: nothing in Dokploy or on any machine changes, and nothing moves yet. Needs Dokploy’s address and an API key an owner or admin made in Dokploy (Settings, Profile, API keys); the key is kept encrypted to read it again. Reading runs in the background: follow it with get_import, which shows what each service would become in ServerOS and what it needs first.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'url' => Schema::string('The address Dokploy opens at, like https://dokploy.example.com.', maxLength: 500),
            'api_key' => Schema::string('A Dokploy API key.', maxLength: 500),
            'machine' => Schema::machine('The machine the services would move to: its id or name. Leave it out to choose later.'),
        ], ['url', 'api_key']);
    }

    /** It calls the Dokploy address it's given. */
    public function openWorld(): bool
    {
        return true;
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageSettings;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'url' => ['required', 'string', 'max:500'],
            'api_key' => ['required', 'string', 'max:500'],
            'machine' => ['sometimes', 'nullable'],
        ]);
        $url = DokployApi::normalise($data['url']);
        if ($url === null) {
            throw new ToolError('That isn’t an address ServerOS can read. Give the one Dokploy opens at, like https://dokploy.example.com.');
        }
        $machine = filled($data['machine'] ?? null) ? $context->machine($data['machine']) : null;

        if (Imports::reading($context->workspace)) {
            throw new ToolError('An import is still being read. Wait for it to finish (get_import), then start another.');
        }
        $import = Imports::start($context->workspace, $context->user, $machine, 'api', $url, ['url' => $url, 'key' => trim($data['api_key'])]);
        $context->record('import.create', $import->label, null, ['platform' => 'dokploy', 'source' => 'api']);

        return [
            'import' => Imports::present($import),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'Reading runs in the background, usually for a few seconds. Call get_import with this id for what would move.',
        ];
    }
}
