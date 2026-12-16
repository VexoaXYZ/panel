<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What a handoff notes when it begins: how Dokploy's Traefik restarts, so a hand back puts that back, and Dokploy's own page's domains. */
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->json('handoff_facts')->nullable()->after('handoff_note');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn('handoff_facts');
        });
    }
};
