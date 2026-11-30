<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Tag\CreateTag;
use App\Mcp\Tools\Tag\DeleteTag;
use App\Mcp\Tools\Tag\ListTags;
use App\Mcp\Tools\Tag\MergeTags;
use App\Mcp\Tools\Tag\TagResources;
use App\Mcp\Tools\Tag\UntagResources;
use App\Mcp\Tools\Tag\UpdateTag;

final class TagTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ListTags::class,
            CreateTag::class,
            UpdateTag::class,
            DeleteTag::class,
            MergeTags::class,
            TagResources::class,
            UntagResources::class,
        ];
    }
}
