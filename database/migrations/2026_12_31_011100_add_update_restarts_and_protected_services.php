<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The services installing each update may restart, from daemons that
        // report it. Null: the daemon didn't say.
        Schema::table('machine_package_updates', function (Blueprint $table) {
            $table->json('services')->nullable();
        });
        // Services an automatic install mustn't restart.
        Schema::table('machines', function (Blueprint $table) {
            $table->json('protected_services')->nullable();
        });
        Schema::table('machine_policies', function (Blueprint $table) {
            $table->json('protected_services')->nullable();
        });
        // What a rollout left out on a machine, and what it may have restarted.
        Schema::table('package_rollout_machines', function (Blueprint $table) {
            $table->json('held_back')->nullable();
            $table->json('restarts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('package_rollout_machines', function (Blueprint $table) {
            $table->dropColumn(['held_back', 'restarts']);
        });
        Schema::table('machine_policies', function (Blueprint $table) {
            $table->dropColumn('protected_services');
        });
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn('protected_services');
        });
        Schema::table('machine_package_updates', function (Blueprint $table) {
            $table->dropColumn('services');
        });
    }
};
