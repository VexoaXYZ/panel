<?php

namespace App\Console\Commands;

use App\Models\Import;
use App\Models\ImportItem;
use App\Support\DaemonJobQueue;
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
        $settled = $this->settleStuck();
        // What an import read includes every app's secrets: it isn't kept longer than it takes to move. One a service has
        // moved from stays, as what ties the moved apps to where they came from, but what it read goes after a month.
        $deleted = Import::query()->where('created_at', '<', now()->subDays(Imports::KEEP_DAYS))
            ->whereDoesntHave('items', fn ($q) => $q->whereNotNull('service')->where('state', ImportItem::DONE))
            ->delete();
        Import::query()->where('created_at', '<', now()->subDays(Imports::KEEP_MOVED_DAYS))->whereNotNull('snapshot')
            ->update(['snapshot' => null, 'updated_at' => now()]);

        $this->info("Failed {$stopped} stopped ".($stopped === 1 ? 'read' : 'reads').", settled {$settled} stuck ".($settled === 1 ? 'move' : 'moves').", deleted {$deleted} old ".($deleted === 1 ? 'import' : 'imports').'.');

        return self::SUCCESS;
    }

    /**
     * Services said to be moving whose deploy is over without word reaching
     * them (the panel stopped waiting, or the machine never answered), or
     * never went out (the worker stopped first): settled from their job, so
     * they don't stay moving for ever. A deploy the panel stopped waiting for
     * may still run on the machine, so it's left until its time is up.
     */
    private function settleStuck(): int
    {
        $settled = 0;
        $items = ImportItem::query()->where('state', ImportItem::DEPLOYING)
            ->where('updated_at', '<', now()->subMinutes(Imports::READ_MINUTES))->with('job', 'node')->get();
        foreach ($items as $item) {
            $job = $item->job;
            if ($job !== null && (($job->isActive() && ! $job->isStale())
                || ($job->state === 'cancelled' && $job->updated_at?->gt(now()->subSeconds(DaemonJobQueue::DEPLOY_TIMEOUT_SECS + 60))))) {
                continue;
            }
            if ($job !== null) {
                // As if its word had come: done, or failed and taken off the machine.
                Imports::jobFinished($job);
            }
            if ($item->fresh()?->state === ImportItem::DEPLOYING) {
                $item->node?->delete();
                $item->forceFill(['state' => ImportItem::FAILED, 'project_node_id' => null,
                    'error' => is_string($line = __('Its deploy didn’t start. Move it again.')) ? $line : 'Its deploy didn’t start. Move it again.'])->save();
            }
            $settled++;
        }

        return $settled;
    }
}
