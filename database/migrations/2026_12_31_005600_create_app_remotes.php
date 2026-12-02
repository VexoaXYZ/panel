<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copies of an app that run on other machines in its project, which its
 * own machine's proxy reaches over the project's private network: one row
 * per app and machine, with the ports the proxy sends to and the step the
 * panel is on (AppNodes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_remotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('service', 255);
            $table->foreignId('node_machine_id')->constrained('machines')->cascadeOnDelete();
            $table->string('commit', 64)->nullable();
            // The app's own release (its deploy or rollback job) the copies are of.
            $table->uuid('release_id')->nullable();
            $table->unsignedSmallInteger('replicas')->default(0);
            $table->unsignedSmallInteger('target')->default(0);
            // What the app's own proxy sends to now, what a step has just
            // started, and what a roll to a new version leaves to retire.
            $table->json('ports')->nullable();
            $table->json('pending_ports')->nullable();
            $table->json('old_ports')->nullable();
            $table->string('state', 20)->default('starting');
            $table->uuid('job_id')->nullable();
            // The app's proxy may still send to ports taken off this row: a
            // list without them is owed until its daemon says it's applied.
            $table->boolean('proxy_owed')->default(false);
            $table->string('error', 500)->nullable();
            // When its copies last failed or were lost (`updated_at` moves on
            // as their proxy is told again).
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->unique(['machine_id', 'service', 'node_machine_id']);
            $table->index('node_machine_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_remotes');
    }
};
