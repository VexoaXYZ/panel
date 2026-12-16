<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a workflow was last saved, and a run started, by someone who
     * may deploy what controls a machine (the dashboard, or a connection
     * allowed to run commands). Workflows from before this keep working.
     */
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->boolean('host_control')->default(true);
        });
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->boolean('host_control')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropColumn('host_control');
        });
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropColumn('host_control');
        });
    }
};
