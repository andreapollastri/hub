<?php

namespace App\Services\Webhooks;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Where a webhook may go. The address is written by a person of a project
 * and the request is made by the server, so it must not become a way to
 * talk to what only the server can reach: its own loopback, and the
 * link-local addresses where a cloud keeps the keys of the machine.
 *
 * The addresses of a private network are allowed: a self-hosted Hub often
 * talks to another machine of the same office.
 */
final class WebhookTarget
{
    private const LOCAL = ['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '::/128', '::1/128', 'fe80::/10', '::ffff:0:0/96'];

    /**
     * The options that hold curl to the addresses that were just checked, so
     * the name cannot point somewhere else between the check and the request.
     *
     * @return array<int, list<string>>
     */
    public static function pin(string $url): array
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80);

        if ($host === '') {
            throw new WebhookException('The address has no host.');
        }

        if (config('hub.webhooks.allow_local')) {
            return [];
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::lookup($host);

        if ($addresses === []) {
            throw new WebhookException('The name '.$host.' does not resolve.');
        }

        foreach ($addresses as $address) {
            if (IpUtils::checkIp($address, self::LOCAL)) {
                throw new WebhookException('The address points to this server itself ('.$address.').');
            }
        }

        return [CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip, $addresses))]];
    }

    /**
     * @return list<string>
     */
    private static function lookup(string $host): array
    {
        $v6 = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_filter([...(@gethostbynamel($host) ?: []), ...array_column($v6, 'ipv6')]));
    }
}
