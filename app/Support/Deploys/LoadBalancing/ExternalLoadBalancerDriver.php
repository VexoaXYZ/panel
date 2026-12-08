<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Models\AppLoadBalancer;
use App\Models\Machine;
use App\Models\User;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployRequest;

/**
 * Bring-your-own load balancer (HAProxy, nginx, Bunny, custom DNS): exposes
 * live origin targets, replica weights, health check path, and copyable
 * configuration snippets for every machine serving the app.
 */
final class ExternalLoadBalancerDriver extends LoadBalancerDriver
{
    public const string KEY = 'external';

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return self::t('External load balancer');
    }

    public function description(): string
    {
        return self::t('Use your own load balancer or DNS. ServerOS lists each machine’s address, weight, health path and ready-to-copy configs.');
    }

    public function needsMultiEntry(): bool
    {
        return true;
    }

    public function available(Machine $entry, string $app): array
    {
        return [
            'usable' => true,
            'reason' => null,
            'details' => [],
        ];
    }

    public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult
    {
        $spec = AppDeploys::spec($entry, $app);
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));

        return new LoadBalancerSyncResult(
            state: AppLoadBalancer::ACTIVE,
            mode: self::KEY,
            hostname: $domains[0] ?? null,
        );
    }

    public function props(AppLoadBalancer $lb, Machine $entry, string $app, array $origins): array
    {
        $spec = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
        $domain = $domains[0] ?? 'app.example.com';
        $healthPath = is_string($spec['health']['path'] ?? null) && $spec['health']['path'] !== '' ? $spec['health']['path'] : '/';
        $expected = is_int($spec['health']['expected_status'] ?? null) && $spec['health']['expected_status'] > 0 ? $spec['health']['expected_status'] : 200;

        $dnsRecords = [];
        $haproxyLines = [
            "backend serveros_{$app}",
            '    mode http',
            '    balance roundrobin',
            "    option httpchk GET {$healthPath}",
            "    http-check send hdr Host {$domain}",
            "    http-check expect status {$expected}",
        ];
        $nginxLines = [
            "upstream serveros_{$app} {",
        ];

        foreach ($origins as $origin) {
            if (! $origin->healthy) {
                continue;
            }
            $addr = $origin->address;
            if ($addr === null || $addr === '') {
                continue;
            }
            $type = str_contains($addr, ':') ? 'AAAA' : 'A';
            $dnsRecords[] = [
                'type' => $type,
                'name' => $domain,
                'value' => $addr,
                'machine' => $origin->machineName,
                'weight' => max(1, $origin->replicas),
            ];
            $safeName = preg_replace('/[^A-Za-z0-9_-]/', '-', $origin->machineName) ?: 'node-'.$origin->machineId;
            $weight = max(1, $origin->replicas);
            $hostPort = str_contains($addr, ':') ? "[{$addr}]:443" : "{$addr}:443";
            $haproxyLines[] = "    server {$safeName} {$hostPort} ssl verify required ca-file /etc/ssl/certs/ca-certificates.crt sni str({$domain}) verifyhost {$domain} weight {$weight} check inter 15s fall 3 rise 2";
            $nginxLines[] = "    server {$hostPort} weight={$weight} max_fails=3 fail_timeout=15s;";
        }

        $nginxLines[] = '}';
        $nginxLines[] = "server {\n    listen 443 ssl;\n    server_name {$domain};\n    location / {\n        proxy_pass https://serveros_{$app};\n        proxy_ssl_server_name on;\n        proxy_ssl_name {$domain};\n        proxy_ssl_verify on;\n        proxy_set_header Host {$domain};\n        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n        proxy_set_header X-Forwarded-Proto https;\n    }\n}";

        return [
            'healthPath' => $healthPath,
            'expectedStatus' => $expected,
            'dnsRecords' => $dnsRecords,
            'haproxy' => implode("\n", $haproxyLines),
            'nginx' => implode("\n", $nginxLines),
        ];
    }
}
