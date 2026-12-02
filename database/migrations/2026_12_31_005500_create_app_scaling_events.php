<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every scaling decision an app's page shows, with its reason: a manual
 * change, a scale up or down the autoscaler made, and why it held steady.
 * A hold for the same reason as the one before it counts up `repeats`
 * instead of adding a row a minute.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_scaling_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('service', 255);
            $table->string('action', 20);
            $table->unsignedSmallInteger('from_replicas');
            $table->unsignedSmallInteger('to_replicas');
            $table->string('reason', 500);
            // The reason as translatable sentences and their values
            // (ScalingReason), so the log reads in its reader's language.
            $table->json('reason_parts')->nullable();
            $table->json('metrics')->nullable();
            $table->uuid('daemon_job_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('repeats')->default(1);
            $table->timestamps();
            $table->index(['machine_id', 'service', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_scaling_events');
    }
};
