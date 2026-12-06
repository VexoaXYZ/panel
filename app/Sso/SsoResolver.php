<?php

namespace App\Sso;

class SsoResolver
{
    /** @return list<string> */
    public function lookup(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $addresses = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }
        if ($addresses === []) {
            $addresses = array_values(array_filter((array) @gethostbynamel($host)));
        }

        return array_values(array_unique($addresses));
    }
}
