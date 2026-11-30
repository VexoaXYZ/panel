<?php

namespace App\Models\Concerns;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

trait HasTags
{
    /** The link table has no foreign key to machines or projects, so their links go with them. */
    protected static function bootHasTags(): void
    {
        static::deleted(fn (self $model) => $model->tags()->detach());
    }

    /** @return MorphToMany<Tag, $this> */
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->orderBy('tags.key');
    }

    /** @return list<int> */
    public function tagIds(): array
    {
        return array_values($this->tags->map(fn (Tag $tag) => $tag->id)->all());
    }

    public function hasTag(int $id): bool
    {
        return $this->tags->contains('id', $id);
    }
}
