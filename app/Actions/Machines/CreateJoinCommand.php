<?php

namespace App\Actions\Machines;

use App\Models\DaemonEnrolment;
use App\Models\Machine;
use App\Models\MachinePolicy;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\PanelCa;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CreateJoinCommand
{
    /**
     * A package's own machine (hostedBy) joins without using the workspace's
     * allowance, and can join as a machine record that's already there
     * (machine), keeping its history: a fresh server takes its place.
     *
     * @param  list<Tag>  $tags  put on the machine as it joins
     * @param  array{provider?: string, region?: string, tier?: string}  $metadata
     * @return array{command: string, token: string, enrolment: DaemonEnrolment}|null
     *
     * @throws RuntimeException
     */
    public function create(
        Workspace $workspace,
        User $user,
        int $minutes = 15,
        bool $replace = false,
        ?MachinePolicy $policy = null,
        array $tags = [],
        array $metadata = [],
        ?string $hostedBy = null,
        ?Machine $machine = null,
    ): ?array {
        if (! config('daemon.install_ready')) {
            throw new RuntimeException('The daemon release is not published yet. Connect machine will be available after the release and gateway are deployed.');
        }

        $installer = config('daemon.install_url');
        $panel = config('daemon.panel_url');
        $releases = config('daemon.releases_url');
        if (! filter_var($installer, FILTER_VALIDATE_URL) || ! filter_var($panel, FILTER_VALIDATE_URL) || ! filter_var($releases, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('The daemon installer is not configured.');
        }
        if (PanelCa::configured() && PanelCa::pem() === null) {
            throw new RuntimeException('The panel’s own certificate isn’t ready yet. Try again in a minute.');
        }
        if ($machine !== null && ($machine->workspace_id !== $workspace->id || $machine->hosted_by === null || $machine->hosted_by !== $hostedBy)) {
            throw new RuntimeException('Only a package’s own machine can be joined as again.');
        }
        foreach ([$policy, ...$tags] as $chosen) {
            if ($chosen !== null && $chosen->workspace_id !== $workspace->id) {
                throw new RuntimeException('That belongs to another workspace.');
            }
        }

        if ($tags !== []) {
            $metadata['tags'] = array_values(array_unique(array_map(fn (Tag $tag) => $tag->id, $tags)));
        }

        $created = DB::transaction(function () use ($workspace, $user, $minutes, $replace, $policy, $metadata, $hostedBy, $machine): ?array {
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            if ($replace) {
                DaemonEnrolment::query()
                    ->where('workspace_id', $locked->id)
                    ->where('user_id', $user->id)
                    ->whereNull('used_at')
                    ->where('expires_at', '>', now())
                    ->update(['expires_at' => now()]);
            }
            $unused = fn () => DaemonEnrolment::query()
                ->where('workspace_id', $locked->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', now());
            $limit = $hostedBy === null ? $locked->machineLimit() : null;
            $full = fn (): bool => $limit !== null && $locked->countedMachines()->count() + $unused()->whereNull('hosted_by')->count() >= $limit;
            if ($full()) {
                $unused()->where('user_id', $user->id)->update(['expires_at' => now()]);
            }
            if ($full()) {
                return null;
            }

            $plain = bin2hex(random_bytes(32));
            $enrolment = DaemonEnrolment::query()->create([
                'workspace_id' => $locked->id,
                'user_id' => $user->id,
                'impersonation_session_id' => AuditContext::sessionId(),
                'token_hash' => hash('sha256', $plain),
                'expires_at' => now()->addMinutes($minutes),
                'machine_policy_id' => $policy?->id,
                'metadata' => $metadata === [] ? null : $metadata,
                'hosted_by' => $hostedBy,
                'machine_id' => $machine?->id,
            ]);

            return [$plain, $enrolment];
        });

        if ($created === null) {
            return null;
        }
        [$token, $enrolment] = $created;

        return [
            'command' => self::command($token),
            'token' => $token,
            'enrolment' => $enrolment,
        ];
    }

    /** The one-line install command for an enrolment token. */
    public static function command(string $token): string
    {
        $installer = escapeshellarg((string) config('daemon.install_url'));
        $panel = (string) config('daemon.panel_url');
        $args = '--token='.escapeshellarg($token).' --panel='.escapeshellarg($panel).' --releases='.escapeshellarg((string) config('daemon.releases_url'));
        $ca = PanelCa::pem();
        if ($ca === null) {
            return 'curl -fsSL '.$installer.' | sudo bash -s -- '.$args;
        }

        // No public certificate to check the panel against: the command
        // fetches its CA, stops unless it matches this SHA-256, and only
        // then trusts it, for the script and (through it) the daemon.
        $hash = hash('sha256', $ca);

        return 'curl -fsSLk -o serveros-panel-ca.crt '.escapeshellarg(rtrim($panel, '/').'/panel-ca.crt')
            .' && echo '.escapeshellarg($hash.'  serveros-panel-ca.crt').' | sha256sum -c'
            .' && curl -fsSL --cacert serveros-panel-ca.crt '.$installer.' | sudo bash -s -- '.$args.' --panel-ca-sha256='.$hash
            .' && rm -f serveros-panel-ca.crt';
    }
}
