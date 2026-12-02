<?php

namespace App\Jobs;

use App\Models\Import;
use App\Models\User;
use App\Support\Imports\Dokploy\DokployMove;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Moves an import's ready services onto its machine, as the person who
 * started it. Each service takes a request or two (its branch, its deploy),
 * so one run moves what fits in about a minute and queues the next run for
 * the rest. One run at a time per import: a second Move while one runs adds
 * nothing it wouldn't do anyway.
 *
 * Whether it may deploy Compose apps is decided by who asked, and kept for
 * every run after: a Compose file can control the machine, so an MCP key
 * that can't run commands doesn't move one, even one that's only ready later.
 */
class MoveImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** How long one run moves services for, inside the job's timeout. */
    public const SECONDS = 50;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public int $importId, public int $userId, public bool $compose = false) {}

    public function handle(DokployMove $move): void
    {
        $import = Import::query()->find($this->importId);
        $user = User::query()->find($this->userId);
        if ($import === null || $user === null) {
            return;
        }

        $lock = Cache::lock("import-move:{$import->id}", $this->timeout + 10);
        if (! $lock->get()) {
            return;
        }
        $more = false;
        try {
            $more = $move->run($import, $user, microtime(true) + self::SECONDS, $this->compose)['more'];
        } catch (\RuntimeException $e) {
            Log::warning('Moving an import failed', ['import' => $import->id, 'error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }
        if ($more) {
            self::dispatch($import->id, $user->id, $this->compose);
        }
    }
}
