<?php

namespace App\Models;

use App\Support\Imports\Dokploy\DokploySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Another platform's setup, read in to move into ServerOS: for now Dokploy,
 * through its API or a project it exported. What was read is kept
 * encrypted, since it holds the apps' env and database passwords, and only
 * a preview of it is ever shown.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $user_id who started it
 * @property int|null $machine_id the machine the services move to
 * @property string $platform dokploy
 * @property string $source api or file
 * @property string $label the address it was read from, or the file's name
 * @property string $status reading, ready or failed
 * @property string|null $error why reading it failed, or (error_field move) why the last move stopped
 * @property string|null $error_field the form field to fix (url, api_key, file, passphrase), or move
 * @property string|null $version the platform's version, when it said
 * @property array{url?: string, key?: string, bundle?: string, passphrase?: string}|null $credentials what reading it needs, dropped once it's read
 * @property Snapshot|null $snapshot
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable|null $moved_at when moving its services last started
 * @property string|null $switch_state its domains: preparing, adopting, checking, switching, settling, switched, failed, reverting or reverted
 * @property string|null $switch_job_id the job switching them (or adopting Dokploy's Traefik first)
 * @property string|null $switch_note what the switch said: each domain, or why it stopped
 * @property CarbonImmutable|null $switched_at
 * @property bool $switch_adopted whether a switch adopted Dokploy's Traefik, to let it go again once nothing is switched
 * @property string|null $handoff_state ports 80 and 443: checking, freeing, routing, verifying, handed, failed, restoring, awaiting (its machine, to restore) or restored
 * @property string|null $handoff_job_id the job handing them over (or back)
 * @property string|null $handoff_attempt changes each time a request takes the handoff on, so a stalled one knows it's no longer its own
 * @property string|null $handoff_note what the handoff said, or why it stopped
 * @property array{restart?: string, dashboard?: list<string>, restores?: int, settled?: bool, adopt?: string|null}|null $handoff_facts what the handoff noted when it began: how Dokploy's Traefik restarts, and Dokploy's own page's domains; then how often the watchdog tried a hand back again, and whether the last try said something serves the ports; and the take-over of Traefik it sent to ask it, until that's over (one that took is held as switch_adopted)
 * @property CarbonImmutable|null $handed_at when Dokploy's Traefik stopped for ServerOS's proxy, until it has the ports back
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read User|null $user
 * @property-read Machine|null $machine
 * @property-read Collection<int, ImportItem> $items
 */
#[Hidden(['credentials', 'snapshot'])]
class Import extends Model
{
    public const READING = 'reading';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** error_field when error is why a move stopped before it was through, not why a read failed. */
    public const MOVE_FAILED = 'move';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'snapshot' => 'encrypted:array',
            'read_at' => 'datetime',
            'moved_at' => 'datetime',
            'switched_at' => 'datetime',
            'switch_adopted' => 'boolean',
            'handed_at' => 'datetime',
            'handoff_facts' => 'array',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ImportItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ImportItem::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
