<?php

return [
    'dokploy' => [
        // Copy data: copies a moved database's data from Dokploy's copy into
        // ServerOS's. Off unless IMPORTS_DOKPLOY_COPY is set: off, its route,
        // API endpoint, MCP tool and button aren't there.
        'copy' => (bool) env('IMPORTS_DOKPLOY_COPY', false),

        // How long one database's copy may run, in seconds: from 10 minutes
        // to a day. The daemon stops a command after an hour today, so more
        // than 3600 needs a daemon that allows longer commands.
        'copy_timeout' => (int) env('IMPORTS_DOKPLOY_COPY_TIMEOUT', 3600),

        // Switch domains on a Dokploy import: a preview, off unless
        // IMPORTS_DOKPLOY_SWITCH is set. Off, its route, API endpoint, MCP
        // tool and buttons aren't there.
        'switch' => (bool) env('IMPORTS_DOKPLOY_SWITCH', false),
    ],
];
