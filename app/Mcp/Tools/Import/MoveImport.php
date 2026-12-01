<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Jobs\MoveImport as MoveImportJob;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Import;
use App\Support\Imports\Imports;

final class MoveImport extends Tool
{
    public function name(): string
    {
        return 'move_import';
    }

    public function title(): string
    {
        return 'Move an import’s services';
    }

    public function description(): string
    {
        return 'Moves an import from Dokploy onto its machine, as Move on the import page does: makes its projects, environments and tags, and deploys every service get_import calls ready as a ServerOS app next to Dokploy, with its env but without its domains, so Dokploy keeps serving. Databases are made empty, with Dokploy’s credentials, and apps are pointed at them; copy_import_data copies their data once they’ve moved. Services that need something or can’t be imported are left. It runs in the background: follow each service’s state (deploying, done, failed and why) in get_import’s moves. Running it again tries only what failed or wasn’t ready. The import must be read and have a machine.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'import' => Schema::integer('The import’s id, as import_from_dokploy returned it.', minimum: 1),
        ], ['import']);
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
        $data = $this->validate($arguments, ['import' => ['required', 'integer', 'min:1']]);
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($data['import'])->first();
        if ($import === null) {
            throw new ToolError('No import #'.$data['import'].' in this workspace. get_import lists recent ones.');
        }
        if ($import->status !== Import::READY) {
            throw new ToolError('That import isn’t read yet ('.$import->status.'). Follow it with get_import.');
        }
        if ($import->machine === null) {
            throw new ToolError('Choose the machine to move it to first, on the import page.');
        }

        $context->record('import.move', $import->label, $import->machine);
        MoveImportJob::dispatch($import->id, $context->user->id);

        return [
            'import' => Imports::present($import),
            'moves' => Imports::moves($import->refresh()),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'Moving runs in the background. Follow each service with get_import.',
        ];
    }
}
