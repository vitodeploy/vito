<?php

namespace App\Support;

class HostResolver
{
    /**
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$v4, ...$v6]));
    }

    /**
     * @return list<string>
     */
    public function ownAddresses(): array
    {
        $interfaces = net_get_interfaces() ?: [];

        $addresses = array_column(array_merge(...array_column($interfaces, 'unicast')), 'address');

        return array_map(Cidr::network(...), $addresses);
    }
}
