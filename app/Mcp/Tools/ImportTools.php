<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Import\GetImport;
use App\Mcp\Tools\Import\ImportFromDokploy;

final class ImportTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ImportFromDokploy::class,
            GetImport::class,
        ];
    }
}
