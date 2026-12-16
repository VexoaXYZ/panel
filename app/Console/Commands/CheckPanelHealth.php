<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Health\PanelHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CheckPanelHealth extends Command
{
    protected $signature = 'panel:check-health';

    protected $description = 'Check the panel’s HTTPS certificate and Cloudflare Tunnel';

    public const WARNED = 'panel-health:certificate-warned';

    public function handle(): int
    {
        $cert = PanelHealth::certificate(fresh: true);
        $tunnel = PanelHealth::tunnel(fresh: true);

        $this->line(match ($cert['status']) {
            'ok', 'expiring', 'expired' => "The certificate for {$cert['host']} expires {$cert['expiresAt']} ({$cert['daysLeft']} days).",
            'local' => "{$cert['host']} uses Caddy’s local certificate, which renews itself.",
            'cloudflare' => 'Cloudflare serves HTTPS for the panel.',
            'plain' => 'The panel isn’t on HTTPS.',
            'unreachable' => "Couldn’t read the certificate for {$cert['host']}.",
        });
        if ($tunnel !== null) {
            $this->line("Cloudflare Tunnel: {$tunnel['status']}.");
        }

        if (in_array($cert['status'], ['expiring', 'expired'], true)) {
            Log::warning('The panel’s HTTPS certificate expires soon.', ['host' => $cert['host'], 'expires_at' => $cert['expiresAt']]);
            // Once a day in the admins' activity, not every hour.
            if (Cache::add(self::WARNED, true, now()->addDay())) {
                foreach ($this->adminWorkspaces() as $workspace) {
                    Activity::system($workspace, 'panel.certificate_expiring', $cert['host'], meta: ['expires_at' => $cert['expiresAt'], 'days' => $cert['daysLeft'], 'expired' => $cert['status'] === 'expired']);
                }
            }
            $this->warn('Fewer than '.PanelHealth::WARN_DAYS.' days left.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return iterable<Workspace> */
    private function adminWorkspaces(): iterable
    {
        $admins = User::query()->where('is_admin', true)->pluck('id')->push(User::query()->min('id'))->filter()->unique();

        return Workspace::query()->whereIn('owner_id', $admins)->get();
    }
}
