<?php

namespace App\Support\Imports;

use App\Jobs\ReadImport;
use App\Models\Import;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Imports\Dokploy\DokployPreview;

/**
 * Starting an import and showing one, for the import page and the MCP tools
 * alike.
 */
final class Imports
{
    /** How long an import is kept: what it read includes every app's secrets, and it's a step on the way to moving, not a record. */
    public const KEEP_DAYS = 7;

    /** How long a read may say it's reading before it counts as stopped. */
    public const READ_MINUTES = 10;

    /** Whether the workspace has a read underway: one at a time, since each can be large. */
    public static function reading(Workspace $workspace): bool
    {
        return Import::query()->where('workspace_id', $workspace->id)->where('status', Import::READING)
            ->where('updated_at', '>=', now()->subMinutes(self::READ_MINUTES))->exists();
    }

    /**
     * Keeps what the import was given and reads it in the background. The
     * caller records it, as the page or the MCP tool it came from.
     *
     * @param  array{url: string, key: string}|array{bundle: string, passphrase: string}  $credentials
     */
    public static function start(Workspace $workspace, ?User $user, ?Machine $machine, string $source, string $label, array $credentials): Import
    {
        $import = Import::query()->forceCreate([
            'workspace_id' => $workspace->id,
            'user_id' => $user?->id,
            'machine_id' => $machine?->id,
            'platform' => 'dokploy',
            'source' => $source,
            'label' => mb_substr($label, 0, 255),
            'status' => Import::READING,
            'credentials' => $credentials,
        ]);
        ReadImport::dispatch($import->id);

        return $import->refresh();
    }

    /**
     * Reads an import again with what it's given anew (the key or the
     * passphrase isn't kept once it's read), keeping what it read until the
     * new read is in. Changes made in Dokploy since show in what would move.
     *
     * @param  array{url: string, key: string}|array{bundle: string, passphrase: string}  $credentials
     */
    public static function readAgain(Import $import, array $credentials): Import
    {
        $import->forceFill(['status' => Import::READING, 'credentials' => $credentials, 'error' => null, 'error_field' => null])->save();
        ReadImport::dispatch($import->id);

        return $import->refresh();
    }

    /**
     * The workspace's recent imports, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(Workspace $workspace): array
    {
        return array_values(Import::query()->where('workspace_id', $workspace->id)->latest('id')->limit(5)->get()
            ->map(fn (Import $import) => self::present($import))->all());
    }

    /** @return array{id: int, platform: string, source: string, label: string, status: string, error: string|null, errorField: string|null, version: string|null, machine: int|null, readAt: string|null, createdAt: string|null} */
    public static function present(Import $import): array
    {
        return [
            'id' => $import->id,
            'platform' => $import->platform,
            'source' => $import->source,
            'label' => $import->label,
            'status' => $import->status,
            'error' => $import->error,
            'errorField' => $import->error_field,
            'version' => $import->version,
            'machine' => $import->machine_id,
            'readAt' => $import->read_at?->toIso8601String(),
            'createdAt' => $import->created_at?->toIso8601String(),
        ];
    }

    /**
     * What would move, once the import is read.
     *
     * @return array{rows: list<array<string, mixed>>, counts: array{ready: int, input: int, skip: int}, projects: int, domains: int, databases: int, warnings: list<string>}|null
     */
    public static function preview(Import $import): ?array
    {
        if ($import->status !== Import::READY || $import->snapshot === null) {
            return null;
        }

        return (new DokployPreview($import->snapshot, $import->workspace, $import->machine))->build();
    }
}
