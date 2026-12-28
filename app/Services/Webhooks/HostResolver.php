<?php

namespace App\Services\Webhooks;

/**
 * The addresses of a host name. A class of its own so that tests can answer.
 */
class HostResolver
{
    /**
     * @return list<string> IPv4 and IPv6 addresses, empty when the name does not resolve
     */
    public function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            $addresses[] = $record['ipv6'];
        }

        return array_values(array_unique($addresses));
    }
}
