<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The access of whoever set the connection up. A connection never gives anyone more than that. Connections
     * made before this have none stored and give up to what an Admin has.
     */
    public function up(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->json('ceiling')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->dropColumn('ceiling');
        });
    }
};
