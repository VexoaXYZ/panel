<?php

namespace App\Mcp\Tools\Backup;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\Backup;
use App\Models\BackupDestination;

final class ListBackupDestinations extends Tool
{
    public function name(): string
    {
        return 'list_backup_destinations';
    }

    public function title(): string
    {
        return 'List backup destinations';
    }

    public function description(): string
    {
        return 'The places this workspace’s backups can go, as the Backups page’s Destinations tab lists them: an S3-compatible bucket (type s3, `where` like s3://bucket/prefix) or another of the workspace’s machines that receives them over SFTP (type machine, with receivingMachine). '
            .'Each has its id and name (update_backup_settings takes either), status (ready, setting_up or failed, with statusMessage saying why), the machines that send their backups there with each one’s schedule, and the latest backup sent there. '
            .'Secret keys, storage endpoints and SSH keys are never shown; a bucket’s access key shows only its last 4 characters (accessKey). add_backup_destination, check_backup_destination and remove_backup_destination add, test and remove them; editing one is on the Backups page.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $workspace = $context->workspace;
        $machines = $workspace->machines()->orderBy('name')->get();
        $destinations = $workspace->backupDestinations()->with('machine:id,name')->orderBy('name')->get();

        $latest = Backup::query()
            ->whereIn('backup_destination_id', $destinations->modelKeys())
            ->whereIn('machine_id', $machines->modelKeys())
            ->selectRaw('max(id) as id')
            ->groupBy('backup_destination_id')
            ->pluck('id');
        $last = Backup::query()->whereKey($latest)->with('machine:id,name')->get()->keyBy('backup_destination_id');

        return [
            'destinations' => $destinations->map(fn (BackupDestination $d) => BackupView::destination($d, $machines, $last->get($d->id)))->values()->all(),
            'count' => $destinations->count(),
            'url' => $context->url('/backups'),
        ];
    }
}
