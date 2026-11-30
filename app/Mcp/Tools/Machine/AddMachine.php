<?php

namespace App\Mcp\Tools\Machine;

use App\Actions\Machines\CreateJoinCommand;
use App\Exceptions\MachineLimitReached;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Audit\NotAudited;
use App\Support\Machines\MachinePolicies;
use App\Support\Tags\Tags;
use RuntimeException;

final class AddMachine extends Tool
{
    private const EXPIRES_MINUTES = 15;

    private const MAX_EXPIRES_MINUTES = 1440;

    public function name(): string
    {
        return 'add_machine';
    }

    public function title(): string
    {
        return 'Connect a new machine';
    }

    public function description(): string
    {
        return 'Starts connecting a new machine (Linux, with root access) to this workspace. Returns a one-line install command to run on that machine as root: it installs the ServerOS daemon, which enrols the machine here. The command works once, within 15 minutes (or expiresInMinutes, up to 1440, for a server that is still being provisioned), and holds a secret: give it to the person to run (or run it there only if they ask you to), and don’t store or share it elsewhere. '
            .'Give policy (a machine policy’s id or name, from list_machine_policies) to choose what the machine collects and sends from its first start: whether services are discovered, logs are sent, IPs are masked and the daemon updates itself. Without one it follows the first policy whose rules match it, else the workspace’s default. Give tags (ids or names; names that aren’t tags yet are made) to put them on it as it joins, and provider, region and tier; policies can apply by those. '
            .'Then call get_machine_connection_status with the enrolmentId to see it arrive (waiting → enrolled → connected → discovered). Refused when the workspace has reached its plan’s machine limit (machines waiting to connect count, until their command expires). '
            .'Also returns the bare token, for provisioning scripts that run the installer themselves: curl -fsSL '.config('daemon.install_url').' | sudo bash -s -- --token=TOKEN.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'expiresInMinutes' => Schema::integer('How long the command works for, in minutes: 15 by default, up to 1440 (a day). Until it’s used or expires, it holds one of the plan’s machine places.', 1, self::MAX_EXPIRES_MINUTES),
            'policy' => Schema::string('The machine policy it follows: an id or name from list_machine_policies, or "default". Leave it out to follow the first policy whose rules match it, else the workspace’s default.', maxLength: 60),
            'tags' => Schema::array(Schema::string('A tag: its id or name.', maxLength: 100), 'Tags to put on it as it joins.', 30),
            'group' => Schema::string('Deprecated, use tags: a tag to put on it as it joins.', maxLength: 60),
            'provider' => Schema::string('Its provider, as you call it (detection fills it in when left out).', maxLength: 60),
            'region' => Schema::string('Its region, like lon1 or eu-west.', maxLength: 60),
            'tier' => Schema::string('Its tier, like performance or budget.', maxLength: 60),
            'labels' => ['type' => 'object', 'description' => 'Deprecated, use tags: {"customer": "acme"} puts the tag customer:acme on it.', 'additionalProperties' => ['type' => ['string', 'null']]],
        ]);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    #[NotAudited('Only makes a join command; the machine joining is recorded when it enrols, credited to whoever made the command')]
    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'expiresInMinutes' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_EXPIRES_MINUTES],
            'policy' => ['sometimes', 'nullable'],
            'tags' => ['sometimes', 'array', 'list', 'max:30'],
            'group' => ['sometimes', 'nullable'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:60'],
            'region' => ['sometimes', 'nullable', 'string', 'max:60'],
            'tier' => ['sometimes', 'nullable', 'string', 'max:60'],
            'labels' => ['sometimes', 'nullable', 'array'],
        ]);
        $metadata = array_filter([
            'provider' => trim((string) ($data['provider'] ?? '')) ?: null,
            'region' => trim((string) ($data['region'] ?? '')) ?: null,
            'tier' => trim((string) ($data['tier'] ?? '')) ?: null,
        ]);
        $workspace = $context->workspace;
        $names = $data['tags'] ?? [];
        if (filled($data['group'] ?? null)) {
            $names[] = MachineGroups::find($context, $data['group'])->id;
        }
        foreach (is_array($data['labels'] ?? null) ? $data['labels'] : [] as $key => $value) {
            if (trim((string) $value) !== '') {
                $names[] = trim((string) $key).':'.trim((string) $value);
            }
        }
        $minutes = (int) ($data['expiresInMinutes'] ?? self::EXPIRES_MINUTES);
        ServerWork::throttle($context, 'connect', 10);

        $tags = Tags::resolve($workspace, $names, create: true);
        $policy = filled($data['policy'] ?? null) ? MachinePolicyRefs::find($context, $data['policy']) : null;

        try {
            $created = app(CreateJoinCommand::class)->create($workspace, $context->user, $minutes, policy: $policy, tags: array_values($tags->all()), metadata: $metadata);
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }

        if ($created === null) {
            throw new ToolError(MachineLimitReached::selfHostedMessage($workspace) ?? 'This workspace has reached its machine limit.'.($workspace->machineLimit() === 0 ? ' It has no plan: choose one in Billing to connect machines.' : ' Remove a machine, or move to a bigger plan in Billing.'));
        }

        $follows = $policy ?? MachinePolicies::ruled($workspace->id)->first(fn ($p) => collect($p->applies_to ?? [])->contains(fn (array $rule) => $rule['field'] === 'tag' && $tags->contains('id', (int) $rule['value']))) ?? MachinePolicies::defaultFor($workspace);

        return [
            'command' => $created['command'],
            'token' => $created['token'],
            'expiresAt' => $created['enrolment']->expires_at->toIso8601String(),
            'enrolmentId' => $created['enrolment']->id,
            'policy' => MachinePolicyRefs::present($follows),
            'tags' => $tags->pluck('name')->all(),
            'details' => $metadata === [] ? null : $metadata,
            'next' => 'Run the command on the new machine as root. Then call get_machine_connection_status with this enrolmentId.',
        ];
    }
}
