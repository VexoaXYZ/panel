<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each OpenID Connect connection gets a redirect URI of its own. The ones made before this
 * keep the shared address until a test sign-in on the new one works, so nobody is locked out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->boolean('shared_redirect_uri')->default(false);
        });

        DB::table('workspace_sso_connections')->where('type', 'oidc')->whereNotNull('issuer')->update(['shared_redirect_uri' => true]);
    }

    public function down(): void
    {
        Schema::table('workspace_sso_connections', function (Blueprint $table) {
            $table->dropColumn('shared_redirect_uri');
        });
    }
};
