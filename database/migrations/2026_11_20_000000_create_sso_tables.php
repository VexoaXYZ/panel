<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_sso_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('uid', 32)->unique();
            $table->string('type', 8);
            $table->string('name', 80);
            $table->boolean('enabled')->default(false);

            $table->string('issuer', 500)->nullable();
            $table->string('client_id', 500)->nullable();
            $table->text('client_secret')->nullable();
            $table->string('scopes', 500)->default('openid email profile');
            $table->json('discovery')->nullable();
            $table->timestamp('discovery_fetched_at')->nullable();
            $table->json('jwks')->nullable();
            $table->timestamp('jwks_fetched_at')->nullable();

            $table->string('idp_entity_id', 500)->nullable();
            $table->string('idp_sso_url', 1000)->nullable();
            $table->json('idp_certificates')->nullable();
            $table->string('idp_metadata_url', 1000)->nullable();
            $table->boolean('sign_requests')->default(false);
            $table->boolean('want_assertions_signed')->default(true);
            $table->text('sp_certificate')->nullable();
            $table->text('sp_private_key')->nullable();
            $table->string('email_attribute', 255)->nullable();
            $table->string('name_attribute', 255)->nullable();
            $table->boolean('allow_idp_initiated')->default(false);

            $table->string('default_role', 16)->default('member');
            $table->foreignId('default_custom_role_id')->nullable()
                ->constrained('workspace_custom_roles')->nullOnDelete();
            $table->string('group_attribute', 255)->default('groups');
            $table->boolean('sync_roles')->default(false);
            $table->timestamp('tested_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('workspace_sso_role_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('group', 255);
            $table->string('role', 16);
            $table->foreignId('custom_role_id')->nullable()
                ->constrained('workspace_custom_roles')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'group']);
        });

        Schema::create('sso_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('workspace_sso_connections')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject', 255);
            $table->string('email', 255);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();

            $table->unique(['connection_id', 'subject']);
            $table->unique(['connection_id', 'user_id']);
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('require_sso')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('require_sso');
        });

        Schema::dropIfExists('sso_identities');
        Schema::dropIfExists('workspace_sso_role_mappings');
        Schema::dropIfExists('workspace_sso_connections');
    }
};
