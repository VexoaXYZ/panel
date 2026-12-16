<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            // off, ask (an agent's run waits for a person) or auto.
            $table->string('agent_access', 8)->default('off')->after('enabled');
        });

        // Workflows made before agent access existed could already be run by agents (MCP, the API):
        // they ask first now rather than refusing, so nothing breaks. New ones start off.
        DB::table('workflows')->update(['agent_access' => 'ask']);

        Schema::table('workflow_runs', function (Blueprint $table) {
            // Which agent started the run, why, and who approved it.
            $table->json('agent')->nullable()->after('trigger');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropColumn('agent');
        });

        Schema::table('workflows', function (Blueprint $table) {
            $table->dropColumn('agent_access');
        });
    }
};
