<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Tools\Machine\ServerWork;
use App\Models\Import;
use App\Support\Imports\Dokploy\DokployHandoff;
use App\Support\Imports\Imports;

final class HandOverImportPorts extends Tool
{
    public function __construct(private readonly DokployHandoff $handoff) {}

    public function name(): string
    {
        return 'hand_over_import_ports';
    }

    /** While handing over is turned on for this panel (imports.dokploy.handoff), or an import has something to hand back. */
    public function enabled(): bool
    {
        return DokployHandoff::enabled() || DokployHandoff::anyToGiveBack();
    }

    public function title(): string
    {
        return 'Hand ports 80 and 443 from Dokploy to ServerOS';
    }

    public function description(): string
    {
        return 'Once switch_import_domains has switched the domains, hands ports 80 and 443 from Dokploy’s Traefik to the machine’s own ServerOS proxy, as Hand over ports on the import page does. Before anything stops: every HTTPS domain has to point at the machine, not at Cloudflare’s proxy or anywhere else, since ServerOS’s proxy gets its certificates over ports 80 and 443 (HTTP-01 or TLS-ALPN); no more HTTPS domains under one registered domain than this panel hands over at once (Let’s Encrypt gives at most 50 new certificates a week for one, and a handoff tried again asks again for those it didn’t get); and Traefik is asked what it serves. A domain no moved app has, a certificate from a DNS challenge, a wildcard or one Traefik was given, or a middleware ServerOS’s proxy wouldn’t carry over (forward auth, an IP allow list, redirects) stops it with nothing changed. Then Traefik is set not to restart and stopped, and each moved app is deployed again with its domains on ServerOS’s proxy, which gets fresh certificates, and on the network it had before the switch joined it to Dokploy’s; the sites are down for about minutes (in the answer) meanwhile, and Dokploy’s own page goes offline with Traefik. Apps behind basic auth in Dokploy get the same login. Last, every domain is asked for from the machine, over HTTPS with a valid certificate where it had one, and has to answer without a server error (5xx): only then is it handed (import.handoff.state). If an app doesn’t take its domains, or a domain doesn’t answer, Dokploy’s Traefik gets the ports back, restarting as it did before; a handoff that stalls is handed back by itself, and a hand back that doesn’t finish is tried again by itself, less often each time. That watchdog runs in the panel: while the panel is down, nothing hands back. With back: true, stops ServerOS’s proxy and starts Dokploy’s Traefik again, then puts the switched apps back on Dokploy’s network where Traefik reaches them, and takes the domains it gave apps behind basic auth off them again (import.handoff.rejoin says one didn’t make it: back: true again tries again), taking over a step still on its way (before Traefik stops, it only stops the check); refused while other apps on the machine have domains on ServerOS’s proxy. Either way it changes what serves the sites: ask the person first, then pass confirm set to the name of the machine the import moved to, exactly. Handing back works even where handing over is turned off. It runs in the background: follow import.handoff in get_import.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'import' => Schema::integer('The import’s id, as import_from_dokploy returned it.', minimum: 1),
            'back' => Schema::boolean('Hand the ports back to Dokploy’s Traefik instead.'),
            'confirm' => Schema::confirm('the name of the machine the import moved to'),
        ], ['import', 'confirm']);
    }

    /** It runs a privileged container on the machine, as a command would. */
    public function scope(): string
    {
        return Scopes::COMMANDS;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageSettings;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $context->require(WorkspacePermission::ManageMachines);
        $data = $this->validate($arguments, ['import' => ['required', 'integer', 'min:1'], 'back' => ['sometimes', 'boolean'], 'confirm' => ['nullable', 'string', 'max:200']]);
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($data['import'])->first();
        if ($import === null) {
            throw new ToolError('No import #'.$data['import'].' in this workspace. get_import lists recent ones.');
        }
        $back = (bool) ($data['back'] ?? false);
        // Turned off, only a hand back of what this import still has to give back.
        if (! DokployHandoff::enabled() && ! ($back && $this->handoff->givesBack($import))) {
            throw new ToolError($back
                ? 'Handing the ports over is turned off on this panel, and this import has nothing to hand back.'
                : 'Handing the ports over isn’t turned on on this panel. Only handing back (back: true) is, for an import that has something to hand back.');
        }
        $machine = $import->machine ?? throw new ToolError('That import has no machine to hand ports over on.');
        ServerWork::confirm($data, $machine->name, 'machine', $back
            ? 'It stops ServerOS’s proxy on '.$machine->name.' and gives ports 80 and 443 back to Dokploy’s Traefik.'
            : 'It stops Dokploy’s Traefik on '.$machine->name.' and puts the moved apps’ domains on ServerOS’s proxy: the sites are down for a few minutes meanwhile.');

        try {
            $plan = $back ? null : $this->handoff->plan($import, $machine);
            $minutes = $back ? null : $this->handoff->minutes($machine, $plan['targets']);
            $domains = $back ? [] : $this->handoff->start($import, $context->user);
            $done = $back ? $this->handoff->back($import, $context->user) : null;
        } catch (\RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
        $context->record(match (true) {
            $done === 'cancelled' => 'import.handoff_cancel',
            $back => 'import.handoff_back',
            default => 'import.handoff',
        }, $import->label, $import->machine);

        return [
            'import' => Imports::present($import->refresh()),
            'domains' => $domains,
            // About how long the sites are down while the apps are deployed again, and what goes offline with Traefik.
            'minutes' => $minutes,
            'warnings' => $plan['warnings'] ?? [],
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'It runs in the background. Follow import.handoff with get_import.',
        ];
    }
}
