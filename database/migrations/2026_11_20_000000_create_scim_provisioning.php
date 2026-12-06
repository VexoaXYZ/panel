<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_scim_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('token_hash', 64)->unique();
            $table->string('token_prefix', 16);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'revoked_at']);
        });

        Schema::create('scim_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('external_id')->nullable();
            $table->string('user_name');
            $table->string('user_name_key');
            $table->boolean('active')->default(true);
            $table->boolean('created_user')->default(false);
            $table->json('resource')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'user_name_key']);
            $table->unique(['workspace_id', 'user_id']);
            $table->index(['workspace_id', 'external_id']);
        });

        Schema::create('scim_groups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('external_id')->nullable();
            $table->string('display_name');
            $table->string('display_name_key');
            $table->timestamps();

            $table->unique(['workspace_id', 'display_name_key']);
            $table->index(['workspace_id', 'external_id']);
        });

        Schema::create('scim_group_members', function (Blueprint $table) {
            $table->foreignId('scim_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scim_user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['scim_group_id', 'scim_user_id']);
            $table->index('scim_user_id');
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('scim_default_role', 16)->default('member');
            $table->foreignId('scim_default_custom_role_id')->nullable()
                ->constrained('workspace_custom_roles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scim_default_custom_role_id');
            $table->dropColumn('scim_default_role');
        });

        Schema::dropIfExists('scim_group_members');
        Schema::dropIfExists('scim_groups');
        Schema::dropIfExists('scim_users');
        Schema::dropIfExists('workspace_scim_tokens');
    }
};
