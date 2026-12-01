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
 * @property CarbonImmutable|null $created_at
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
