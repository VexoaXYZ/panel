<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            // How many the daemon was told to keep when it took this backup,
            // or null when it wasn't told (it then counts a failed upload
            // toward those kept, too).
            $table->unsignedSmallInteger('keep')->nullable()->after('trigger');
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->dropColumn('keep');
        });
    }
};
