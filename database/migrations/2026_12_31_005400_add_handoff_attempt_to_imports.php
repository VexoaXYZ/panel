<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('handoff_attempt', 32)->nullable()->after('handoff_job_id');
        });
        Schema::table('import_items', function (Blueprint $table) {
            $table->string('handoff_host', 64)->nullable()->after('handoff_note');
        });
    }

    public function down(): void
    {
        Schema::table('import_items', function (Blueprint $table) {
            $table->dropColumn('handoff_host');
        });
        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn('handoff_attempt');
        });
    }
};
