<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Tools\Machine\ServerWork;
use App\Models\Import;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Imports;

final class CopyImportData extends Tool
{
    public function __construct(private readonly DokployData $data) {}

    public function enabled(): bool
    {
        return DokployData::enabled();
    }

    public function name(): string
    {
        return 'copy_import_data';
    }

    public function title(): string
    {
        return 'Copy an import’s database data';
    }

    public function description(): string
    {
        return 'Copies the data of every database move_import moved (PostgreSQL, MySQL, MariaDB and MongoDB) from Dokploy’s copy into ServerOS’s, as Copy data on the import page does. It replaces everything the ServerOS copy holds: anything written to it since is lost. A database is skipped when an app that uses it (one in its project, or one in another project whose env names it, which move_import pointed at it) has a domain on ServerOS, since its ServerOS copy may be live. ServerOS adopts Dokploy’s database container for the copy, which changes nothing about it, and lets go of it after. The dump streams into the ServerOS container, which has to answer as that container before anything in it is emptied, and every table’s rows in the dump are checked against the ServerOS copy: the counts are the dump’s, from when it was taken (for MongoDB, mongorestore’s count of the documents it read from the dump), never Dokploy’s live database, which keeps taking writes. MySQL and MariaDB dump only InnoDB tables at a single moment, and MongoDB dumps each collection at its own. A failed PostgreSQL copy rolls back and changes nothing; a failed MySQL, MariaDB or MongoDB copy may leave the ServerOS copy empty or partial. Only the database Dokploy names is copied; the note names any other databases on the same server. Dokploy keeps serving and taking writes, so copy again right before switching domains. Redis is a cache and starts empty. Can’t be undone: ask the person first, then pass confirm set to the name of the machine the import moved to, exactly. It runs in the background: each database’s data state (adopting, copying, copied with its row check, failed or skipped and why) is in get_import’s moves.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'import' => Schema::integer('The import’s id, as import_from_dokploy returned it.', minimum: 1),
            'confirm' => Schema::confirm('the name of the machine the import moved to'),
        ], ['import', 'confirm']);
    }

    public function destructive(): bool
    {
        // It replaces what the ServerOS databases hold.
        return true;
    }

    public function scope(): string
    {
        // It runs a script in Dokploy's database containers.
        return Scopes::COMMANDS;
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageSettings;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['import' => ['required', 'integer', 'min:1'], 'confirm' => ['nullable', 'string', 'max:200']]);
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($data['import'])->first();
        if ($import === null) {
            throw new ToolError('No import #'.$data['import'].' in this workspace. get_import lists recent ones.');
        }
        if (! $import->items()->where('state', 'done')->whereNotNull('service')->exists()) {
            throw new ToolError('Nothing has moved yet: move_import first, then copy the data once its databases are done.');
        }
        // It runs a script in database containers on the machine, which takes what managing machines does.
        $context->require(WorkspacePermission::ManageMachines);
        $machine = $import->machine ?? throw new ToolError('That import has nothing moved to copy into.');
        ServerWork::confirm($data, $machine->name, 'machine', 'It replaces everything ServerOS’s copy of each moved database on '.$machine->name.' holds.');

        try {
            $started = $this->data->start($import, $context->user);
        } catch (\RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
        if ($started > 0) {
            $context->record('import.copy', $import->label, $import->machine, ['databases' => $started]);
        }

        return [
            'import' => Imports::present($import),
            'started' => $started,
            'moves' => Imports::moves($import->refresh()),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => $started > 0
                ? 'Copying runs in the background. Follow each database’s data with get_import.'
                : 'No copy started: each database’s data in moves says why (skipped, already copying, or failed).',
        ];
    }
}
