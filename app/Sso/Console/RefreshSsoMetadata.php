<?php

namespace App\Sso\Console;

use App\Sso\Models\WorkspaceSsoConnection;
use App\Sso\SamlMetadataRefresher;
use Illuminate\Console\Command;
use Throwable;

class RefreshSsoMetadata extends Command
{
    protected $signature = 'sso:refresh-metadata';

    protected $description = 'Read each SAML connection’s IdP metadata from its URL again, picking up new signing certificates';

    public function handle(SamlMetadataRefresher $refresher): int
    {
        $counts = ['unchanged' => 0, 'changed' => 0, 'failed' => 0];
        WorkspaceSsoConnection::query()
            ->where('type', 'saml')
            ->whereNotNull('idp_metadata_url')
            ->with('workspace')
            ->each(function (WorkspaceSsoConnection $connection) use ($refresher, &$counts): void {
                try {
                    $counts[$refresher->refresh($connection)]++;
                } catch (Throwable $e) {
                    report($e);
                    $counts['failed']++;
                }
            });

        $this->info("Metadata read again: {$counts['changed']} changed, {$counts['unchanged']} unchanged, {$counts['failed']} failed.");

        return self::SUCCESS;
    }
}
