<?php

namespace App\Jobs;

use App\Models\Import;
use App\Models\User;
use App\Support\Imports\Dokploy\DokployMove;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Moves an import's ready services onto its machine, as the person who
 * started it. Each service takes a request or two (its branch, its deploy),
 * so one run moves what fits in about a minute and queues the next run for
 * the rest. One move at a time per import: it holds the import's lock from
 * when it's started until its last run ends, so a second Move meanwhile is
 * told it's already moving rather than queued to do nothing.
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

    /** How long a queued run holds the lock for before it starts: long enough for a busy queue. */
    private const QUEUED_SECONDS = 300;

    public int $tries = 1;

    public int $timeout = 80;

    /**
     * @param  string|null  $owner  the lock this run was queued with, which it takes over
     */
    public function __construct(public int $importId, public int $userId, public bool $compose = false, public ?string $owner = null) {}

    /**
     * Queues a move of the import, holding its lock: false, and nothing
     * queued, when a move of it is already running or queued.
     */
    public static function start(Import $import, User $user, bool $compose): bool
    {
        $lock = self::lock($import->id, self::QUEUED_SECONDS);
        if (! $lock->get()) {
            return false;
        }
        // Why the last move stopped is old news once another starts.
        if ($import->error_field === Import::MOVE_FAILED) {
            $import->forceFill(['error' => null, 'error_field' => null])->save();
        }
        self::dispatch($import->id, $user->id, $compose, $lock->owner());

        return true;
    }

    /** Whether a move of the import is queued or running, before or between its services' deploys. */
    public static function underway(Import $import): bool
    {
        $lock = self::lock($import->id, 0);

        // Every cache store's lock can say whether anyone holds it, though the contract doesn't promise it.
        return $lock instanceof CacheLock && $lock->isLocked();
    }

    public function handle(DokployMove $move): void
    {
        // The lock it was queued with is let go, and taken again for as long as a run lasts.
        if ($this->owner !== null) {
            self::lock($this->importId, 0, $this->owner)->release();
        }
        $import = Import::query()->find($this->importId);
        $user = User::query()->find($this->userId);
        if ($import === null || $user === null) {
            return;
        }

        $lock = self::lock($import->id, $this->timeout + 10);
        if (! $lock->get()) {
            return;
        }
        $more = false;
        try {
            $more = $move->run($import, $user, microtime(true) + self::SECONDS, $this->compose)['more'];
        } catch (\RuntimeException $e) {
            Log::warning('Moving an import failed', ['import' => $import->id, 'error' => $e->getMessage()]);
            // Kept on the import, so the page and get_import say why nothing (more) moved: the machine went offline, say.
            Import::query()->whereKey($import->id)->where('status', Import::READY)
                ->update(['error' => mb_substr($e->getMessage(), 0, 1000), 'error_field' => Import::MOVE_FAILED]);
        } finally {
            $lock->release();
        }
        if ($more) {
            self::start($import, $user, $this->compose);
        }
    }

    private static function lock(int $import, int $seconds, ?string $owner = null): Lock
    {
        return Cache::lock("import-move:{$import}", $seconds, $owner);
    }
}
