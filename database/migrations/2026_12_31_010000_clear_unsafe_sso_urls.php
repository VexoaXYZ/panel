<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Browsers are sent to these addresses. Any saved before they were checked that isn't a web address goes.
    public function up(): void
    {
        if (! Schema::hasTable('workspace_sso_connections')) {
            return;
        }
        foreach (['idp_sso_url', 'idp_slo_url', 'idp_slo_response_url', 'idp_metadata_slo_url'] as $column) {
            if (! Schema::hasColumn('workspace_sso_connections', $column)) {
                continue;
            }
            DB::table('workspace_sso_connections')
                ->whereNotNull($column)
                ->whereRaw("lower({$column}) not like ?", ['https://%'])
                ->whereRaw("lower({$column}) not like ?", ['http://%'])
                ->update([$column => null]);
        }
    }

    public function down(): void {}
};
