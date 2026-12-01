<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('handoff_state', 16)->nullable()->after('switched_at');
            $table->string('handoff_job_id', 36)->nullable()->index()->after('handoff_state');
            $table->text('handoff_note')->nullable()->after('handoff_job_id');
            $table->timestamp('handed_at')->nullable()->after('handoff_note');
        });
        Schema::table('import_items', function (Blueprint $table) {
            $table->string('handoff_state', 16)->nullable()->after('route_job_id');
            $table->string('handoff_job_id', 36)->nullable()->index()->after('handoff_state');
            $table->text('handoff_note')->nullable()->after('handoff_job_id');
        });
    }

    public function down(): void
    {
        Schema::table('import_items', function (Blueprint $table) {
            $table->dropIndex(['handoff_job_id']);
            $table->dropColumn(['handoff_state', 'handoff_job_id', 'handoff_note']);
        });
        Schema::table('imports', function (Blueprint $table) {
            $table->dropIndex(['handoff_job_id']);
            $table->dropColumn(['handoff_state', 'handoff_job_id', 'handoff_note', 'handed_at']);
        });
    }
};
