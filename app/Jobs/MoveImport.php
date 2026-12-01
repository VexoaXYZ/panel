<?php

namespace App\Jobs;

use App\Models\Import;
use App\Models\User;
use App\Support\Imports\Dokploy\DokployMove;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Moves an import's ready services onto its machine, as the person who
 * started it. Resolving each repository's branch and queueing each deploy
 * takes a request or two per service, so it runs here.
 */
class MoveImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public int $importId, public int $userId) {}

    public function handle(DokployMove $move): void
    {
        $import = Import::query()->find($this->importId);
        $user = User::query()->find($this->userId);
        if ($import === null || $user === null) {
            return;
        }
        try {
            $move->run($import, $user);
        } catch (\RuntimeException $e) {
            Log::warning('Moving an import failed', ['import' => $import->id, 'error' => $e->getMessage()]);
        }
    }
}
