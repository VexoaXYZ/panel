<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Backup\AddBackupDestination;
use App\Mcp\Tools\Backup\CheckBackupDestination;
use App\Mcp\Tools\Backup\ListBackupDestinations;
use App\Mcp\Tools\Backup\ListBackups;
use App\Mcp\Tools\Backup\RemoveBackupDestination;
use App\Mcp\Tools\Backup\RestoreBackup;
use App\Mcp\Tools\Backup\RunBackup;
use App\Mcp\Tools\Backup\UpdateBackupSettings;

final class BackupTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ListBackups::class,
            ListBackupDestinations::class,
            AddBackupDestination::class,
            CheckBackupDestination::class,
            RemoveBackupDestination::class,
            RunBackup::class,
            RestoreBackup::class,
            UpdateBackupSettings::class,
        ];
    }
}
