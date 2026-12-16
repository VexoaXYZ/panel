<?php

namespace App\Mcp\Tools\Backup;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Audit\NotAudited;
use App\Support\Backups\BackupDestinations;

final class CheckBackupDestination extends Tool
{
    public function __construct(private readonly BackupDestinations $destinations) {}

    public function name(): string
    {
        return 'check_backup_destination';
    }

    public function title(): string
    {
        return 'Check a backup destination';
    }

    public function description(): string
    {
        return 'Checks that backups can go to a destination now. A bucket (type s3) gets a small test upload with its saved keys, as when it was added, and you get back why it was turned down if it was: wrong keys, no such bucket, a wrong region or an endpoint that can’t be reached. '
            .'A machine (type machine) is checked for being set up and online. ok is true when backups can go there; problem says why not. Nothing about the destination changes.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'destination' => Schema::string('The backup destination: its id or name (list_backup_destinations shows them).', maxLength: 120),
        ], ['destination']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function openWorld(): bool
    {
        return true;
    }

    #[NotAudited('Uploads a test file to the bucket or looks at the machine; nothing in the panel changes')]
    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['destination' => ['required', 'max:120', BackupView::reference()]]);
        $destination = BackupView::findDestination($context, $data['destination']);
        BackupView::throttle($context, 'That’s a lot of checks in a minute.');

        $problem = $this->destinations->check($destination);

        return [
            'ok' => $problem === null,
            'problem' => $problem,
            'destination' => BackupView::destination($destination->load('machine'), $context->workspace->machines()->get()),
            'note' => match (true) {
                $problem !== null => "Backups can’t go to {$destination->name} right now: {$problem}",
                $destination->type === 's3' => "{$destination->name} took a test upload.",
                default => "{$destination->name} is set up and online.",
            },
        ];
    }
}
