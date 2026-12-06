<?php

return [
    'dokploy' => [
        // Copy data: copies a moved database's data from Dokploy's copy into
        // ServerOS's. Off unless IMPORTS_DOKPLOY_COPY is set: off, its route,
        // API endpoint, MCP tool and button aren't there.
        'copy' => (bool) env('IMPORTS_DOKPLOY_COPY', false),
    ],
];
