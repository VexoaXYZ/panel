<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the connection trusted when its people last linked or proved their accounts: the issuer and client, or
     * the entity ID and certificates. Empty until the connection is next changed, which reads it from the row.
     */
    public function up(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->json('proved_trust')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->dropColumn('proved_trust');
        });
    }
};
