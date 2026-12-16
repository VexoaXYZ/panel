<?php

namespace App\Mcp\Tools\Backup;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Backups\BackupDestinations;

final class RemoveBackupDestination extends Tool
{
    public function __construct(private readonly BackupDestinations $destinations) {}

    public function name(): string
    {
        return 'remove_backup_destination';
    }

    public function title(): string
    {
        return 'Remove a backup destination';
    }

    public function description(): string
    {
        return 'Removes a backup destination, as the Backups page’s Remove does. Machines that sent their backups there stop backing up until they get another destination (update_backup_settings). Backups already in the bucket or on the machine are left there; for a machine, the key ServerOS used to send to it stops working. '
            .'Can’t be undone: ask the person first, then pass confirm set to the destination’s name exactly.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'destination' => Schema::string('The backup destination: its id or name (list_backup_destinations shows them).', maxLength: 120),
            'confirm' => Schema::confirm('the destination’s name'),
        ], ['destination', 'confirm']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'destination' => ['required', 'max:120', BackupView::reference()],
            'confirm' => ['nullable', 'string', 'max:200'],
        ]);
        $destination = BackupView::findDestination($context, $data['destination']);

        $given = $data['confirm'] ?? null;
        if (! is_string($given) || trim($given) === '') {
            throw new ToolError("This can’t be undone. Check with the person first, then call again with confirm set to the destination’s name exactly: “{$destination->name}”.");
        }
        if (trim($given) !== $destination->name) {
            throw new ToolError("confirm doesn’t match. It must be the destination’s name exactly: “{$destination->name}”. Nothing was changed.");
        }

        $stopped = $destination->machines()->orderBy('name')->pluck('name')->all();
        $removed = ['id' => $destination->id, 'name' => $destination->name, 'type' => $destination->type, 'where' => $destination->describe()];
        $this->destinations->remove($destination, $context->user);
        $context->record('backup_destination.remove', $destination->name);

        return [
            'removed' => $removed,
            'machinesStopped' => $stopped,
            'note' => "Removed {$removed['name']}. Backups already there are untouched."
                .($stopped === [] ? '' : ' These machines no longer back up until they get another destination: '.implode(', ', $stopped).'.'),
        ];
    }
}
