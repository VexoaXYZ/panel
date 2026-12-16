<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * OpenBao accounts connected before the AppRole path field have no auth_mount
 * in their credentials, so their fingerprint (a hash of the credentials) never
 * matches the same account connected again, which always has one, and it
 * isn't caught as connected already. They get the default path they've
 * always signed in at, and the fingerprint that goes with it. A row whose new
 * fingerprint another row in its workspace already has is that duplicate,
 * and is left as it is for its workspace to disconnect.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('integrations')->where('provider', 'openbao')->select(['id', 'workspace_id', 'credentials'])->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                try {
                    $credentials = json_decode(Crypt::decryptString((string) $row->credentials), true);
                } catch (DecryptException) {
                    continue;
                }
                if (! is_array($credentials) || array_key_exists('auth_mount', $credentials)) {
                    continue;
                }
                $credentials['auth_mount'] = 'approle';
                ksort($credentials);
                $fingerprint = hash_hmac('sha256', "openbao\n".json_encode($credentials), (string) config('app.key'));
                if (DB::table('integrations')->where('workspace_id', $row->workspace_id)->where('provider', 'openbao')->where('fingerprint', $fingerprint)->exists()) {
                    continue;
                }
                DB::table('integrations')->where('id', $row->id)->update([
                    'credentials' => Crypt::encryptString((string) json_encode($credentials)),
                    'fingerprint' => $fingerprint,
                ]);
            }
        });
    }

    // Nothing to undo: a credential that names the default path signs in where one without it did.
    public function down(): void {}
};
