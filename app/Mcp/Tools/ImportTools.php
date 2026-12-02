<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Import\CopyImportData;
use App\Mcp\Tools\Import\GetImport;
use App\Mcp\Tools\Import\HandOverImportPorts;
use App\Mcp\Tools\Import\ImportFromDokploy;
use App\Mcp\Tools\Import\MoveImport;
use App\Mcp\Tools\Import\SwitchImportDomains;

final class ImportTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ImportFromDokploy::class,
            GetImport::class,
            MoveImport::class,
            CopyImportData::class,
            SwitchImportDomains::class,
            HandOverImportPorts::class,
        ];
    }
}
