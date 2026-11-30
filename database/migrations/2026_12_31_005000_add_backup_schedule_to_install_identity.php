<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            $table->string('backup_time', 5)->default('03:17');
            // 0 is Sunday, as in cron; null backs up every day.
            $table->unsignedTinyInteger('backup_weekday')->nullable();
            $table->unsignedSmallInteger('backup_keep')->default(14);
        });
    }

    public function down(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            $table->dropColumn(['backup_time', 'backup_weekday', 'backup_keep']);
        });
    }
};
