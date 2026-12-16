<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            // Per service, the oldest backup still on the machine when it was
            // told to keep more: anything older was already removed, so a
            // higher number never brings it back.
            $table->json('backup_kept_from')->nullable()->after('backup_keep');
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn('backup_kept_from');
        });
    }
};
