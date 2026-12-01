<?php

namespace App\Jobs;

use App\Models\Import;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Dokploy\DokployBundle;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\ImportFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Reads what an import was given (a Dokploy address and key, or an export
 * file and its passphrase) into its snapshot. Opening an export takes
 * several seconds of scrypt, and an API with many services takes a request
 * each, so it runs here rather than in the request.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 */
class ReadImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $importId) {}

    public function handle(): void
    {
        $import = Import::query()->find($this->importId);
        if ($import === null || $import->status !== Import::READING) {
            return;
        }
        $credentials = $import->credentials ?? [];

        try {
            $snapshot = match ($import->source) {
                'api' => (new DokployApi((string) ($credentials['url'] ?? ''), (string) ($credentials['key'] ?? '')))->read(),
                'file' => self::fromFile((string) ($credentials['bundle'] ?? ''), (string) ($credentials['passphrase'] ?? '')),
                default => throw new ImportFailed('Unknown import source.'),
            };
            if (DokploySnapshot::count($snapshot) === 0) {
                throw new ImportFailed(self::t('Dokploy has no services to import there. Add the key of an owner or admin, who sees every project.'), $import->source === 'api' ? 'api_key' : null);
            }
            $import->forceFill([
                'status' => Import::READY,
                'snapshot' => $snapshot,
                'version' => $snapshot['version'] === null ? null : mb_substr($snapshot['version'], 0, 40),
                'error' => null,
                'error_field' => null,
                'read_at' => now(),
                // A file isn't needed again once it's read; an address and key are, to read it again.
                'credentials' => $import->source === 'file' ? null : $credentials,
            ])->save();
        } catch (ImportFailed $e) {
            $import->forceFill([
                'status' => Import::FAILED,
                'error' => $e->getMessage(),
                'error_field' => $e->field,
                'credentials' => $import->source === 'file' ? null : $credentials,
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('Reading an import failed', ['import' => $import->id, 'error' => $e->getMessage()]);
            $import->forceFill([
                'status' => Import::FAILED,
                'error' => self::t('Something went wrong reading it. Try again, and if it keeps happening, let us know.'),
                'credentials' => $import->source === 'file' ? null : $credentials,
            ])->save();
        }
    }

    public function failed(\Throwable $e): void
    {
        // Only once its time is up: a second delivery of a read that's still
        // running fails too, and mustn't mark it failed under the first.
        Import::query()->whereKey($this->importId)->where('status', Import::READING)
            ->where('created_at', '<', now()->subSeconds($this->timeout))->update([
                'status' => Import::FAILED,
                'error' => self::t('Reading it took too long. Try again.'),
            ]);
    }

    /** @return Snapshot */
    private static function fromFile(string $bundle, string $passphrase): array
    {
        $tree = DokployBundle::open($bundle, $passphrase);

        return DokploySnapshot::make([$tree], [], null, $tree['warnings']);
    }

    private static function t(string $text): string
    {
        return is_string($line = __($text)) ? $line : $text;
    }
}
