<?php

namespace App\Support\Workflows;

use App\Models\Workflow;

/**
 * Whether AI agents (the Fixes agent, Ask AI, MCP and API clients) may run a
 * workflow: never (off), with a person's approval each time (ask), or on
 * their own (auto). A workflow with a step that stops or destroys something
 * is never auto.
 */
final class AgentAccess
{
    public const OFF = 'off';

    public const ASK = 'ask';

    public const AUTO = 'auto';

    public const LEVELS = [self::OFF, self::ASK, self::AUTO];

    /** Steps that stop, replace or remove things, or run code: an agent never runs them without a person. */
    public const DESTRUCTIVE = ['stop', 'command', 'promote', 'copy_data', 'release', 'agent'];

    public static function destructive(string $kind): bool
    {
        return in_array($kind, self::DESTRUCTIVE, true);
    }

    /**
     * @param  array{nodes?: list<array<string, mixed>>, edges?: list<array<string, mixed>>}  $graph
     * @return list<string> the kinds of its destructive steps, once each
     */
    public static function destructiveKinds(array $graph): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (array $node) => (string) ($node['kind'] ?? ''), $graph['nodes'] ?? []),
            fn (string $kind) => self::destructive($kind),
        )));
    }

    /** @param  array{nodes?: list<array<string, mixed>>, edges?: list<array<string, mixed>>}  $graph */
    public static function ceiling(array $graph): string
    {
        return self::destructiveKinds($graph) === [] ? self::AUTO : self::ASK;
    }

    /** @param  array{nodes?: list<array<string, mixed>>, edges?: list<array<string, mixed>>}  $graph */
    public static function clamp(?string $access, array $graph): string
    {
        $access = in_array($access, self::LEVELS, true) ? $access : self::OFF;

        return $access === self::AUTO && self::ceiling($graph) === self::ASK ? self::ASK : $access;
    }

    public static function of(Workflow $workflow): string
    {
        return $workflow->internal ? self::OFF : self::clamp($workflow->agent_access, $workflow->graph);
    }
}
