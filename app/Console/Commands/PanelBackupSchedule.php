<?php

namespace App\Console\Commands;

use App\Support\Updates\PanelBackups;
use Illuminate\Console\Command;

class PanelBackupSchedule extends Command
{
    protected $signature = 'panel:backup-schedule';

    protected $description = 'Tell the server when to back the install up and how many backups to keep, as chosen in the panel';

    public function handle(): int
    {
        $this->line(PanelBackups::forServer());

        return self::SUCCESS;
    }
}
