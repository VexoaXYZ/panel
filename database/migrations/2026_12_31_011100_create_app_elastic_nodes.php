<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_elastic_nodes', function (Blueprint $table) {
            $table->id();
            // Kept (machine_id null) when the app's machine goes while its
            // cloud server can't be deleted yet, so the retry isn't lost.
            $table->foreignId('machine_id')->nullable()->constrained('machines')->nullOnDelete();
            $table->string('service', 120);
            $table->foreignId('integration_id')->constrained('integrations')->cascadeOnDelete();
            $table->foreignId('integration_operation_id')->nullable()->constrained('integration_operations')->nullOnDelete();
            $table->foreignId('node_machine_id')->nullable()->constrained('machines')->nullOnDelete();
            $table->string('server_id', 120);
            $table->string('name', 120);
            $table->string('location', 80);
            $table->string('server_type', 80);
            $table->decimal('hourly_cost', 10, 4)->nullable();
            $table->string('currency', 8)->nullable();
            $table->string('state', 24)->default('provisioning');
            $table->string('error', 500)->nullable();
            // When it failed (never came up, or its machine went): kept once
            // its server is deleted, so repeated failures pause new workers.
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('idle_since')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->timestamps();

            $table->index(['machine_id', 'service', 'state']);
            $table->index(['integration_id', 'server_id']);
            $table->index('node_machine_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_elastic_nodes');
    }
};
