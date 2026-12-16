<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            // How many backups of each service the machine keeps to restore
            // from. 7 is what every daemon kept before it could be chosen.
            $table->unsignedSmallInteger('backup_keep')->default(7)->after('backup_schedule');
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn('backup_keep');
        });
    }
};
