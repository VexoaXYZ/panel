<?php

namespace App\Console\Commands;

use App\Models\Import;
use App\Support\Imports\Imports;
use Illuminate\Console\Command;

class TidyImports extends Command
{
    protected $signature = 'imports:tidy';

    protected $description = 'Fail imports whose read stopped without saying so (dropping what they were read with), and delete imports older than a week that nothing has moved from';

    public function handle(): int
    {
        // A read whose worker died never says it failed, and would keep its key or export and passphrase.
        $stopped = Import::query()->where('status', Import::READING)
            ->where('created_at', '<', now()->subMinutes(Imports::READ_MINUTES))
            ->update([
                'status' => Import::FAILED,
                'error' => is_string($line = __('Reading it took too long. Try again.')) ? $line : 'Reading it took too long. Try again.',
                'credentials' => null,
                'updated_at' => now(),
            ]);
        // What an import read includes every app's secrets: it isn't kept longer than it takes to move. One whose services
        // have moved stays: it's what ties the moved apps to where they came from, for the steps after the move.
        $deleted = Import::query()->where('created_at', '<', now()->subDays(Imports::KEEP_DAYS))
            ->whereDoesntHave('items', fn ($q) => $q->whereNotNull('service'))
            ->delete();

        $this->info("Failed {$stopped} stopped ".($stopped === 1 ? 'read' : 'reads').", deleted {$deleted} old ".($deleted === 1 ? 'import' : 'imports').'.');

        return self::SUCCESS;
    }
}
