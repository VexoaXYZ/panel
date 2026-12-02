<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('switch_state', 16)->nullable()->after('moved_at');
            $table->string('switch_job_id', 36)->nullable()->index()->after('switch_state');
            $table->text('switch_note')->nullable()->after('switch_job_id');
            $table->timestamp('switched_at')->nullable()->after('switch_note');
        });
        Schema::table('import_items', function (Blueprint $table) {
            $table->string('route_state', 16)->nullable()->after('data_at');
            $table->string('route_job_id', 36)->nullable()->index()->after('route_state');
        });
    }

    public function down(): void
    {
        Schema::table('import_items', function (Blueprint $table) {
            $table->dropIndex(['route_job_id']);
            $table->dropColumn(['route_state', 'route_job_id']);
        });
        Schema::table('imports', function (Blueprint $table) {
            $table->dropIndex(['switch_job_id']);
            $table->dropColumn(['switch_state', 'switch_job_id', 'switch_note', 'switched_at']);
        });
    }
};
