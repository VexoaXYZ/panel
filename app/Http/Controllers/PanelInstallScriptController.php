<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * The script that installs the panel itself on a server
 * (docker/self-hosted/install.sh), at a short address:
 *
 *   curl -fsSL https://serveros.com/panel.sh | sudo bash
 *
 * /install.sh is the other one: it connects a machine to this panel.
 */
class PanelInstallScriptController extends Controller
{
    public function __invoke(): Response
    {
        $path = base_path('docker/self-hosted/install.sh');

        abort_unless(is_file($path), 404);

        return response((string) file_get_contents($path), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
