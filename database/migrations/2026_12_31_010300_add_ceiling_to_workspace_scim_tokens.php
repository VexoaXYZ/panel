<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The access whoever made the token had then. A token never gives or takes away more than that. Tokens made
     * before this have none stored and go by what their maker has now.
     */
    public function up(): void
    {
        Schema::table('workspace_scim_tokens', function (Blueprint $table) {
            $table->json('ceiling')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_scim_tokens', function (Blueprint $table) {
            $table->dropColumn('ceiling');
        });
    }
};
