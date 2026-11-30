<?php

namespace App\Models;

use App\Support\Tags\Tags;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * A workspace's own word for some of its machines and projects. A name like
 * "team:infra" is scoped: a resource has one tag per scope at most.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $key the name in lower case, unique in the workspace
 * @property string $color one of Tags::COLORS
 * @property string|null $description
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 */
class Tag extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return MorphToMany<Machine, $this> */
    public function machines(): MorphToMany
    {
        return $this->morphedByMany(Machine::class, 'taggable');
    }

    /** @return MorphToMany<Project, $this> */
    public function projects(): MorphToMany
    {
        return $this->morphedByMany(Project::class, 'taggable');
    }

    /** The part before the first colon, when there is something on both sides. */
    public function scope(): ?string
    {
        return Tags::scopeOf($this->name);
    }

    /** @return array{id: int, name: string, color: string, description: string|null, scope: string|null} */
    public function toPageProps(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'color' => $this->color,
            'description' => $this->description,
            'scope' => $this->scope(),
        ];
    }
}
