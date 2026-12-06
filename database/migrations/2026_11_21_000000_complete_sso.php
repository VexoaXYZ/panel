<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->index('workspace_id');
                $table->dropUnique(['workspace_id']);
            } else {
                $table->dropUnique(['workspace_id']);
                $table->index('workspace_id');
            }
        });

        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->text('sp_encryption_certificate')->nullable();
            $table->text('sp_encryption_private_key')->nullable();
            $table->text('sp_encryption_next_certificate')->nullable();
            $table->text('sp_encryption_next_private_key')->nullable();
            $table->boolean('require_encrypted_assertions')->default(false);
            $table->string('idp_slo_url', 1000)->nullable();
            $table->string('idp_metadata_slo_url', 1000)->nullable();
            $table->string('idp_slo_response_url', 1000)->nullable();
            $table->timestamp('idp_metadata_refreshed_at')->nullable();
            $table->string('idp_metadata_error', 500)->nullable();
        });

        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->boolean('require_encrypted_assertions')->default(true)->change();
        });

        Schema::create('workspace_sso_connection_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('workspace_sso_connections')->cascadeOnDelete();
            $table->foreignId('email_domain_id')->unique()->constrained('workspace_email_domains')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('sso_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('workspace_sso_connections')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('session_id', 255)->index();
            $table->string('saml_name_id', 500)->nullable();
            $table->string('saml_name_id_format', 255)->nullable();
            $table->string('saml_session_index', 255)->nullable();
            $table->string('oidc_sid', 255)->nullable();
            $table->string('oidc_sub', 255)->nullable();
            $table->text('id_token')->nullable();
            $table->timestamps();

            $table->index(['connection_id', 'saml_name_id']);
            $table->index(['connection_id', 'oidc_sid']);
            $table->index(['connection_id', 'oidc_sub']);
        });

        $now = now();
        foreach (DB::table('workspace_sso_connections')->get(['id', 'workspace_id']) as $connection) {
            $domains = DB::table('workspace_email_domains')
                ->where('workspace_id', $connection->workspace_id)
                ->whereNotNull('verified_at')
                ->pluck('id');
            foreach ($domains as $domain) {
                DB::table('workspace_sso_connection_domains')->insertOrIgnore([
                    'connection_id' => $connection->id,
                    'email_domain_id' => $domain,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_sessions');
        Schema::dropIfExists('workspace_sso_connection_domains');

        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->dropColumn([
                'sp_encryption_certificate', 'sp_encryption_private_key',
                'sp_encryption_next_certificate', 'sp_encryption_next_private_key',
                'require_encrypted_assertions', 'idp_slo_url', 'idp_metadata_slo_url', 'idp_slo_response_url',
                'idp_metadata_refreshed_at', 'idp_metadata_error',
            ]);
        });

        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->dropIndex(['workspace_id']);
            $table->unique('workspace_id');
        });
    }
};
