<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every finished daemon job looks up the copies waiting on it
 * (AppNodes::jobFinished()), by app_remotes.job_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_remotes', function (Blueprint $table) {
            $table->index('job_id');
        });
    }

    public function down(): void
    {
        Schema::table('app_remotes', function (Blueprint $table) {
            $table->dropIndex(['job_id']);
        });
    }
};
