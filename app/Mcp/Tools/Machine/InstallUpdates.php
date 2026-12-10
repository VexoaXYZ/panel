<?php

namespace App\Mcp\Tools\Machine;

use App\Http\Controllers\MachineUpdatesController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Machines\PackageUpdates;
use App\Support\Machines\UpdateRestarts;

final class InstallUpdates extends Tool
{
    private const TIMEOUT = 1800;

    public function __construct(private readonly ServerWork $work) {}

    public function name(): string
    {
        return 'install_updates';
    }

    public function title(): string
    {
        return 'Install operating system updates';
    }

    public function description(): string
    {
        return 'Installs operating system updates on a machine with its package manager: all of them, only security updates (security_only), or just the packages named (names as get_updates_result lists them; needs a daemon that can, see canPick). Package upgrades can restart the services they belong to: get_updates_result lists, per package, the services it may restart (services: via "unit" means its upgrade restarts that service by convention, "program" that it may). Tell the person which services, ask first, and pass confirm set to the machine’s name exactly. '
            .'Updates that may restart a service the machine protects are refused unless confirm_protected is true; ask the person about those services by name before setting it. One install at a time per machine. '
            .'It runs as a job that can take many minutes: pass wait (up to 25 seconds) or follow it with get_updates_result (or get_job). If the result says a reboot is needed, reboot_machine does that, once the person agrees.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'confirm' => Schema::confirm('the machine’s name'),
            'security_only' => Schema::boolean('Only security updates (default false: everything waiting). Ignored when packages are named.'),
            'packages' => Schema::array(Schema::string('A package name, like openssl or libc6:amd64.', maxLength: 200), 'Just these packages, by name.', 500),
            'confirm_protected' => Schema::boolean('Install updates that may restart a service this machine protects. Only once the person has agreed to restarting those services.'),
            'wait' => ServerWork::waitSchema(),
        ], ['machine', 'confirm']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', ServerWork::reference()],
            'confirm' => ['nullable', 'string', 'max:200'],
            'security_only' => ['sometimes', 'boolean'],
            'packages' => ['sometimes', 'array', 'list', 'min:1', 'max:500'],
            'packages.*' => ['string', 'max:200', 'not_regex:/-$/', 'regex:'.PackageUpdates::NAME_PATTERN],
            'confirm_protected' => ['sometimes', 'boolean'],
            'wait' => ServerWork::waitRules(),
        ], [
            'packages.*.regex' => 'Package names are letters, digits and + . _ : ~ -, and can’t start with a dash.',
            'packages.*.not_regex' => 'A package name can’t end with a dash.',
        ]);
        $machine = $context->machine($data['machine']);
        ServerWork::confirm($data, $machine->name, 'machine', 'Package upgrades can restart the services they belong to.');
        ServerWork::throttle($context, 'install-updates', 5);
        $securityOnly = ! isset($data['packages']) && (bool) ($data['security_only'] ?? false);

        if (($running = ServerWork::installing($machine)) !== null) {
            throw new ToolError("Updates are already being installed on this machine (job {$running->id}). get_updates_result follows it.");
        }
        if (isset($data['packages']) && ! MachineUpdatesController::canPick($machine)) {
            throw new ToolError('This machine’s daemon can only install every update. Update it with “sudo serverosd update” to pick which ones.');
        }

        $packages = isset($data['packages']) ? array_values(array_unique($data['packages'])) : null;
        $installing = array_values(array_filter(PackageUpdates::stored($machine), fn (array $p) => $packages !== null ? in_array($p['name'], $packages, true) : (! $securityOnly || $p['security'])));
        $held = UpdateRestarts::heldBack($installing, UpdateRestarts::protected($machine));
        $protected = array_values(array_unique(array_merge([], ...array_column($held, 'units'))));
        if ($held !== [] && ! ($data['confirm_protected'] ?? false)) {
            throw new ToolError('This may restart '.implode(' and ', $protected).', which this machine protects ('.implode(', ', array_column($held, 'name')).'). Ask the person, then pass confirm_protected, or leave those packages out.');
        }

        [$kind, $job] = $packages !== null
            ? ['package_install', ['type' => 'package_install', 'packages' => $packages]]
            : ['package_updates', ['type' => 'package_updates', 'apply' => true, 'security_only' => $securityOnly]];

        $record = $this->work->queue($context, $machine, $kind, $job, self::TIMEOUT);
        $context->record('machine.update', $machine->name, $machine, [
            'security_only' => $securityOnly,
            'packages' => $packages !== null ? count($packages) : null,
            ...($protected !== [] ? ['protected' => $protected] : []),
        ]);

        return [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'mayRestart' => UpdateRestarts::summarise($installing),
            'restartsKnown' => UpdateRestarts::known($installing),
            ...MachineView::updatesJob($machine, $context->waitForJob($record, (int) ($data['wait'] ?? 0))),
        ];
    }
}
