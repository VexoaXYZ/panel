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

        // How recent each moved database's copy has to be for the apps that
        // use it to switch, in minutes. Dokploy's apps take writes until the
        // switch, and what they write after the copy stays in Dokploy's
        // database, so the copy has to be from right before: long enough to
        // copy and then switch, short enough that little is written between.
        'switch_copied_within' => (int) env('IMPORTS_DOKPLOY_SWITCH_COPIED_WITHIN', 30),

        // Handing ports 80 and 443 from Dokploy's Traefik to the machine's proxy: Hand over ports, its API endpoint and
        // MCP tool. Off unless IMPORTS_DOKPLOY_HANDOFF is set. Turned off, a handoff already partway is still handed back.
        'handoff' => (bool) env('IMPORTS_DOKPLOY_HANDOFF', false),

        // The most HTTPS domains under one registered domain (example.com, example.co.uk) a handoff takes. ServerOS's
        // proxy gets a new certificate for each, and Let's Encrypt gives at most 50 a week for one registered domain.
        'handoff_certificates' => (int) env('IMPORTS_DOKPLOY_HANDOFF_CERTIFICATES', 20),
    ],
];
