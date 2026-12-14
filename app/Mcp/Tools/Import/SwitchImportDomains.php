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
use App\Support\Imports\Dokploy\DokploySwitch;
use App\Support\Imports\Imports;

final class SwitchImportDomains extends Tool
{
    public function __construct(private readonly DokploySwitch $switch) {}

    public function name(): string
    {
        return 'switch_import_domains';
    }

    /** Turned off, it's still there while an import has a switch to take back: switching back is the way out. */
    public function enabled(): bool
    {
        return DokploySwitch::on() || DokploySwitch::anyToSwitchBack();
    }

    public function title(): string
    {
        return 'Switch an import’s domains to ServerOS';
    }

    public function description(): string
    {
        return 'Sends the domains of every app move_import moved to ServerOS’s copy, as Switch domains on the import page does, through Dokploy’s own Traefik, which keeps ports 80 and 443 and the certificates: the apps join Dokploy’s network, ServerOS reads Traefik’s routes and asks each copy straight from Traefik, then adds its own routes ahead of Dokploy’s and checks each domain answers through Traefik as its copy does. A copy must answer no worse than its domain does now through Dokploy: never a server error (5xx), and no error at all where the domain answers without one. If one doesn’t, the domains go back to where they were. An app Traefik does more for than send it requests (basic auth, redirects, paths it strips or adds, middlewares, sign-in, its own entry point) stays on Dokploy with all its domains, as does an app whose env still names one of Dokploy’s services (which it would reach on Dokploy’s network), and any app sharing a host with something that stays; held lists them with why. While the domains are switched, those apps can’t roll back, leave Dokploy’s network or be removed, the import isn’t read again, and the machine can’t move to another workspace or be removed. Nothing switches until every moved database its apps use (in their project, or named in their env) has its data copied (copy_import_data) within the last '.DokploySwitch::copiedWithin().' minutes, since Dokploy’s apps take writes until the switch: the error, and held, say which. Redis needs no copy. With back: true, first checks Dokploy’s app for each switched domain answers straight from Traefik (no server error), and if one doesn’t, changes nothing and says which domains (import.switch.silent in get_import): start those apps in Dokploy and switch back again, or keep the domains on ServerOS. Only if the person says those domains may stop working, pass force: true as well to switch back anyway. Otherwise it takes ServerOS’s routes out so Dokploy serves every domain again, then puts each app the switch joined to Dokploy’s network back on the network it had (on Dokploy’s network, Dokploy’s services answer to their names). Anything written to ServerOS’s databases while the domains were switched is lost: Dokploy’s databases never got it. Ask the person first, then pass confirm set to the name of the machine the import moved to, exactly, to switch and to switch back. Switching back works even where switching is turned off. It runs in the background: follow import.switch in get_import.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'import' => Schema::integer('The import’s id, as import_from_dokploy returned it.', minimum: 1),
            'back' => Schema::boolean('Switch the domains back to Dokploy instead. Anything written to ServerOS’s databases while they were switched is lost.'),
            'force' => Schema::boolean('With back: switch back even where Dokploy’s app doesn’t answer for a domain, which then stops working until it runs in Dokploy again. Ask the person first.'),
            'confirm' => Schema::confirm('the name of the machine the import moved to'),
        ], ['import', 'confirm']);
    }

    public function scope(): string
    {
        // It writes routes into Dokploy's Traefik, from inside its container.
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
        $data = $this->validate($arguments, ['import' => ['required', 'integer', 'min:1'], 'back' => ['sometimes', 'boolean'], 'force' => ['sometimes', 'boolean'], 'confirm' => ['nullable', 'string', 'max:200']]);
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($data['import'])->first();
        if ($import === null) {
            throw new ToolError('No import #'.$data['import'].' in this workspace. get_import lists recent ones.');
        }
        // It runs on the machine, which takes what managing machines does.
        $context->require(WorkspacePermission::ManageMachines);
        $back = (bool) ($data['back'] ?? false);
        if (! $back && ! DokploySwitch::on()) {
            throw new ToolError('Switching domains isn’t turned on on this panel. Only switching back (back: true) is.');
        }
        $force = (bool) ($data['force'] ?? false);
        if ($force && ! $back) {
            throw new ToolError('force goes with back: true only.');
        }
        $machine = $import->machine ?? throw new ToolError('That import has nothing moved to switch to.');
        ServerWork::confirm($data, $machine->name, 'machine', match (true) {
            $force => 'Dokploy gets every domain again, even ones its apps don’t answer for, which stop working until they run in Dokploy again. Anything written to ServerOS’s databases on '.$machine->name.' while they were switched is lost.',
            $back => 'Dokploy serves every domain again, and anything written to ServerOS’s databases on '.$machine->name.' while they were switched is lost.',
            default => 'The moved apps’ domains go to ServerOS’s copies on '.$machine->name.', and their databases take the writes from then on.',
        });

        try {
            $domains = $back ? [] : $this->switch->start($import, $context->user);
            if ($back) {
                $this->switch->back($import, $context->user, $force);
            }
        } catch (\RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
        $context->record($back ? 'import.switch_back' : 'import.switch', $import->label, $import->machine, $force ? ['force' => true] : []);

        return [
            'import' => Imports::present($import->refresh()),
            'domains' => $domains,
            // Apps that stay on Dokploy, and why, by Dokploy service.
            'held' => array_filter(array_map(fn (array $row) => $row['held'], $this->switch->rows($import))),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'It runs in the background. Follow import.switch with get_import.',
        ];
    }
}
