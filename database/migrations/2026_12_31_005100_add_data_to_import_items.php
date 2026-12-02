<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_items', function (Blueprint $table) {
            $table->string('data_state', 16)->nullable()->after('error');
            $table->string('data_job_id', 36)->nullable()->index()->after('data_state');
            $table->text('data_note')->nullable()->after('data_job_id');
            $table->timestamp('data_at')->nullable()->after('data_note');
            // Whether ServerOS adopted Dokploy's container to copy from it, so it lets go again after.
            $table->boolean('data_adopted')->default(false)->after('data_at');
        });
    }

    public function down(): void
    {
        Schema::table('import_items', function (Blueprint $table) {
            $table->dropIndex(['data_job_id']);
            $table->dropColumn(['data_state', 'data_job_id', 'data_note', 'data_at', 'data_adopted']);
        });
    }
};
