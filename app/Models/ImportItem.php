<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing an import made in ServerOS, keyed by what it came from in
 * Dokploy, so running the import again picks up only what isn't done: a
 * project (`project:<id>`), an environment (`environment:<id>`), or a
 * service (`<kind>:<id>`) and the deploy that moves it.
 *
 * @property int $id
 * @property int $import_id
 * @property string $key
 * @property int|null $project_id
 * @property int|null $environment_id
 * @property int|null $project_node_id
 * @property string|null $service the app's name on the machine
 * @property string|null $daemon_job_id the deploy that moves it
 * @property string $state deploying, done or failed
 * @property string|null $error
 * @property string|null $data_state for a database: adopting, copying, copied, failed or skipped
 * @property string|null $data_job_id the job copying its data (adopting Dokploy's container first)
 * @property string|null $data_note what the copy said: its row check, or why it failed
 * @property CarbonImmutable|null $data_at when its data last copied
 * @property string|null $data_adopted the Dokploy container ServerOS adopted to copy from, until the machine says it let go of it
 * @property string|null $route_state for an app with domains, in the latest switch: joining (Dokploy's network), ready, failed, held (on Dokploy, route_note says why), sent (its routes went to Traefik), or leaving (Dokploy's network, after a switch back)
 * @property string|null $route_job_id the deploy that joins it to Dokploy's network, or takes it off again
 * @property string|null $route_note why it stays on Dokploy when the domains switch, as Traefik showed
 * @property bool $routed whether its domains are, or may be, routed to it through Dokploy's Traefik
 * @property array<string, mixed>|null $route_from the network it had before a switch joined it to Dokploy's, until a switch back puts it back
 * @property CarbonImmutable|null $created_at
 * @property string|null $handoff_state its domains on ServerOS's proxy: waiting, sending, guarding, locking, routing, routed or failed; then, once handed back, rejoining (going back on Dokploy's network) or unjoined (it didn't)
 * @property string|null $handoff_job_id the job putting them there
 * @property string|null $handoff_note why it didn't
 * @property string|null $handoff_host the placeholder domain it waits on while its basic auth login is set
 * @property CarbonImmutable|null $updated_at
 * @property-read Import $import
 * @property-read DaemonJob|null $job
 * @property-read ProjectNode|null $node
 * @property-read Project|null $project
 */
class ImportItem extends Model
{
    public const DEPLOYING = 'deploying';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data_at' => 'datetime', 'routed' => 'boolean', 'route_from' => 'array'];
    }

    /** @return BelongsTo<Import, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /** @return BelongsTo<DaemonJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(DaemonJob::class, 'daemon_job_id');
    }

    /** @return BelongsTo<ProjectNode, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(ProjectNode::class, 'project_node_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
