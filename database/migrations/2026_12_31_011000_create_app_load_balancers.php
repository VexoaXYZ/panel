<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Load balancing state for a scaled app: which driver distributes traffic
 * across its machines (entry proxy, Cloudflare LB or proxied multi-origin DNS,
 * dedicated edge proxies, a cloud provider LB, external/BYO, or an extension),
 * external resource IDs, synced origins, and optional encrypted TLS material.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_load_balancers', function (Blueprint $table) {
            $table->id();
            // Kept (machine_id null) when its machine goes while a removal is
            // still failing, so billed resources are never forgotten.
            $table->foreignId('machine_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('service', 255);
            $table->string('driver', 60)->default('entry_proxy');
            $table->string('mode', 40)->nullable();
            $table->foreignId('integration_id')->nullable()->constrained('integrations')->nullOnDelete();
            $table->string('external_id', 255)->nullable();
            $table->string('pool_id', 255)->nullable();
            $table->string('monitor_id', 255)->nullable();
            $table->string('region', 80)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->string('address', 255)->nullable();
            $table->json('origins')->nullable();
            $table->json('config')->nullable();
            $table->longText('secrets')->nullable();
            $table->string('state', 24)->default('idle');
            $table->string('error', 500)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['machine_id', 'service'], 'app_lb_machine_service_unique');
            $table->index('integration_id', 'app_lb_integration_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_load_balancers');
    }
};
