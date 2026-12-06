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
use App\Models\ImportItem;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokployMove;
use App\Support\Imports\Dokploy\DokployPreview;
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
        return 'Moves an import from Dokploy onto its machine, as Move on the import page does: makes its projects, environments and tags, and deploys every service get_import calls ready as a ServerOS app next to Dokploy, with its env but without its domains, so Dokploy keeps serving. Databases are made empty, with Dokploy’s credentials, and apps are pointed at them; '.(DokployData::enabled() ? 'copy_import_data copies their data once they’ve moved.' : 'their data moves in a later step.').' Services that need something or can’t be imported are left, and so are Compose apps unless this connection may run commands, on this run and every run it queues. It runs in the background: follow each service’s state (deploying, done, failed and why) in get_import’s moves. Running it again tries only what failed or wasn’t ready. The import must be read and have a machine.';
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
        if (Imports::cleared($import)) {
            throw new ToolError(Imports::clearedMessage().' Read it again with import_from_dokploy and this import’s id (one read through the API), or on the import page.');
        }
        if ($import->machine === null) {
            throw new ToolError('Choose the machine to move it to first, on the import page.');
        }
        // It deploys onto a machine, which takes what deploying does.
        $context->require(WorkspacePermission::ManageMachines);
        try {
            DokployMove::assertOwnMachine($import, $import->machine);
        } catch (\RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
        // A Compose file can control the machine in ways a check of its text can't rule out, so moving one takes what
        // running commands does. On the import page it's the person's own file going onto their own machine.
        $moves = Imports::moves($import);
        $compose = collect(Imports::preview($import)['rows'] ?? [])->contains(fn (array $row) => $row['kind'] === 'compose'
            && $row['state'] === DokployPreview::READY && ! in_array($moves[$row['key']]['state'] ?? null, [ImportItem::DEPLOYING, ImportItem::DONE], true));
        if ($compose && ! $context->allows(Scopes::COMMANDS)) {
            throw new ToolError($context->via === 'assistant'
                ? 'This import has a Compose app, and its Compose file can control Docker on the machine (root access), so Ask AI doesn’t move it. Tell the person to move it from the import page.'
                : 'This import has a Compose app, and its Compose file can control Docker on the machine (root access), so moving it needs a connection allowed to run commands. Reconnect and allow “Run commands” (it needs two-factor authentication), or move it from the import page.');
        }

        // Kept for every run after this one, so a Compose app that only turns ready later still needs the scope.
        if (! MoveImportJob::start($import, $context->user, compose: $context->allows(Scopes::COMMANDS))) {
            throw new ToolError('It’s already moving. Follow it with get_import, and move it again once that’s done.');
        }
        $context->record('import.move', $import->label, $import->machine);

        return [
            'import' => Imports::present($import),
            'moves' => Imports::moves($import->refresh()),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'Moving runs in the background. Follow each service with get_import.',
        ];
    }
}
