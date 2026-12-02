<?php

namespace App\Console\Commands;

use App\Jobs\ReadImport;
use App\Models\Import;
use App\Support\Imports\Imports;
use Illuminate\Console\Command;

class TidyImports extends Command
{
    protected $signature = 'imports:tidy';

    protected $description = 'Fail imports whose read stopped without saying so (dropping what they were read with), and delete imports older than a week';

    public function handle(): int
    {
        // A read whose worker died never says it failed, and would keep its key or export and passphrase.
        // One read again keeps what it read before.
        $stopped = 0;
        $error = is_string($line = __('Reading it took too long. Try again.')) ? $line : 'Reading it took too long. Try again.';
        foreach (Import::query()->where('status', Import::READING)->where('updated_at', '<', now()->subMinutes(Imports::READ_MINUTES))->get() as $import) {
            ReadImport::stop($import, $error);
            $stopped++;
        }
        // What an import read includes every app's secrets: it isn't kept longer than it takes to move.
        // From when it was last read: reading it again starts the week again.
        $deleted = Import::query()->where(fn ($q) => $q->where('read_at', '<', now()->subDays(Imports::KEEP_DAYS))
            ->orWhere(fn ($q) => $q->whereNull('read_at')->where('created_at', '<', now()->subDays(Imports::KEEP_DAYS))))->delete();

        $this->info("Failed {$stopped} stopped ".($stopped === 1 ? 'read' : 'reads').", deleted {$deleted} old ".($deleted === 1 ? 'import' : 'imports').'.');

        return self::SUCCESS;
    }
}
