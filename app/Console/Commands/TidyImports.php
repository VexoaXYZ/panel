<?php

namespace App\Console\Commands;

use App\Jobs\ReadImport;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokployHandoff;
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Imports\Imports;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class TidyImports extends Command
{
    protected $signature = 'imports:tidy';

    protected $description = 'Fail imports whose read stopped without saying so (dropping what they were read with), and delete imports older than a week that nothing has moved from';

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
        $settled = $this->settleStuck() + app(DokployData::class)->settleStuck();
        // A Traefik a switch adopted, whose unadopt couldn't be sent or failed on the machine, is asked again.
        app(DokploySwitch::class)->releaseStuck();
        // What an import read includes every app's secrets: it isn't kept longer than it takes to move. One a service has
        // moved from, or is still moving from, stays, as what ties the moved apps to where they came from, but what it read
        // goes after a month.
        // Both from when it was last read: reading it again starts them again.
        $deleted = Import::query()->where(fn ($q) => $this->readBefore($q, Imports::KEEP_DAYS))
            ->whereDoesntHave('items', fn ($q) => $q->whereNotNull('service')->whereIn('state', [ImportItem::DEPLOYING, ImportItem::DONE]))
            ->delete();
        // Not while its domains are, or may be, on ServerOS: switching back and keeping the switched apps on Traefik's network read it.
        Import::query()->where(fn ($q) => $this->readBefore($q, Imports::KEEP_MOVED_DAYS))->whereNotNull('snapshot')
            ->where(fn ($q) => $q->whereNull('switch_state')->orWhereNotIn('switch_state', [...DokploySwitch::BUSY, 'switched']))->whereNull('switched_at')
            ->whereNull('handed_at')->where(fn ($q) => $q->whereNull('handoff_state')->orWhereNotIn('handoff_state', DokployHandoff::BUSY))
            ->update(['snapshot' => null, 'updated_at' => now()]);

        $this->info("Failed {$stopped} stopped ".($stopped === 1 ? 'read' : 'reads').", settled {$settled} stuck ".($settled === 1 ? 'move' : 'moves').", deleted {$deleted} old ".($deleted === 1 ? 'import' : 'imports').'.');

        return self::SUCCESS;
    }

    /**
     * Imports last read (or, never read, made) more than so many days ago.
     *
     * @param  Builder<Import>  $query
     */
    private function readBefore($query, int $days): void
    {
        $query->where('read_at', '<', now()->subDays($days))
            ->orWhere(fn ($q) => $q->whereNull('read_at')->where('created_at', '<', now()->subDays($days)));
    }

    /**
     * Services said to be moving whose deploy is over without word reaching
     * them (the panel stopped waiting, or the machine never answered), or
     * never went out (the worker stopped first): settled from their job, so
     * they don't stay moving for ever. A deploy the panel stopped waiting for
     * may still run on the machine, so it's left until its time is up. One
     * whose worker stopped after its deploy went out but before it was noted
     * is found by its service, and settled from that.
     */
    private function settleStuck(): int
    {
        $settled = 0;
        $items = ImportItem::query()->where('state', ImportItem::DEPLOYING)
            ->where('updated_at', '<', now()->subMinutes(Imports::READ_MINUTES))->with('job', 'node', 'import')->get();
        foreach ($items as $item) {
            $job = $item->job ?? $this->unnoted($item);
            if ($job !== null && (($job->isActive() && ! $job->isStale()) || Imports::justCancelled($job))) {
                continue;
            }
            if ($job !== null) {
                // As if its word had come: done, or failed and taken off the machine.
                Imports::jobFinished($job);
            }
            $fresh = $item->fresh();
            // Unless a later deploy of the service carries it on (a retry from its job page): that deploy's word settles it.
            if ($fresh?->state === ImportItem::DEPLOYING && ($job === null || $fresh->daemon_job_id === $job->id)) {
                $item->node?->delete();
                $item->forceFill(['state' => ImportItem::FAILED, 'project_node_id' => null,
                    'error' => is_string($line = __('Its deploy didn’t start. Move it again.')) ? $line : 'Its deploy didn’t start. Move it again.'])->save();
            }
            $settled++;
        }

        return $settled;
    }

    /**
     * The deploy that went out for an item whose worker stopped before
     * noting it: its service's, on its machine, sent by this import's move,
     * since the item last changed. Someone's own deploy of a service with
     * that name isn't it: a failed one would be taken off with its data.
     * Noted now, so its word settles the item like any other.
     */
    private function unnoted(ImportItem $item): ?DaemonJob
    {
        $machine = $item->node->machine_id ?? $item->import->machine_id;
        if ($item->service === null || $machine === null || $item->updated_at === null) {
            return null;
        }
        $job = DaemonJob::query()->where('machine_id', $machine)->where('kind', 'deploy')->where('service', $item->service)
            ->where('trigger', Imports::trigger($item->import_id))
            ->where('created_at', '>=', $item->updated_at)
            ->whereNotIn('id', ImportItem::query()->whereNotNull('daemon_job_id')->select('daemon_job_id'))
            ->oldest()->first();
        if ($job !== null) {
            $item->forceFill(['daemon_job_id' => $job->id])->save();
        }

        return $job;
    }
}
