<?php

namespace App\Services\Webhooks;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Says whether Hub may call an address.
 *
 * Whoever manages a repository chooses where its webhooks go, and the call
 * leaves from the server: without a check it could reach what only the server
 * can, such as a database on localhost or the metadata of a cloud provider.
 * So the address is https, and its host is on the public internet. The host is
 * resolved once and the call goes to what was checked, not to what the name
 * says a moment later.
 */
final class WebhookAddress
{
    /** Not public, whatever filter_var says: multicast, and the ways to write an IPv4 address inside an IPv6 one. */
    private const REFUSED = ['0.0.0.0/8', '224.0.0.0/4', 'ff00::/8', '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', 'fec0::/10'];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * What can be said without asking the DNS.
     *
     * @return array{host: string, port: int}
     */
    public function parse(string $url): array
    {
        $parts = parse_url($url);
        $private = (bool) config('hub.webhooks.allow_private');
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (! is_array($parts) || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url) === 1 || ($parts['host'] ?? '') === '' || ! in_array($scheme, ['http', 'https'], true)) {
            throw new WebhookException('This is not an address Hub can call. Write it in full: https://webhooks.example.com/shop.');
        }

        if ($scheme !== 'https' && ! $private) {
            throw new WebhookException('The address must start with https://.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebhookException('The address cannot carry a user name or a password. The secret signs the call.');
        }

        $host = strtolower(trim($parts['host'], '[]'));

        // Plain names only. Any other way to write one (accents, %61, a dot at the end) may mean something else to curl.
        if (! self::isAddress($host) && preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host) !== 1) {
            throw new WebhookException('Write the host as the DNS does: letters, digits, dots and dashes.');
        }

        if (! $private && ($host === 'localhost' || str_ends_with($host, '.localhost') || (self::isAddress($host) && ! self::isPublic($host)))) {
            throw self::refused();
        }

        return ['host' => $host, 'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }

    /**
     * The addresses to call, all of them checked.
     *
     * @return array{host: string, port: int, addresses: list<string>}
     */
    public function resolve(string $url): array
    {
        $target = $this->parse($url);
        $addresses = self::isAddress($target['host']) ? [$target['host']] : $this->resolver->resolve($target['host']);

        if ($addresses === []) {
            throw new WebhookException('The host name does not resolve.');
        }

        // One private address among public ones is enough to refuse: which one the call would reach is not ours to choose.
        if (! config('hub.webhooks.allow_private') && array_filter($addresses, fn (string $address) => ! self::isPublic($address)) !== []) {
            throw self::refused();
        }

        return $target + ['addresses' => $addresses];
    }

    private static function isAddress(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    private static function isPublic(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! IpUtils::checkIp($address, self::REFUSED);
    }

    private static function refused(): WebhookException
    {
        return new WebhookException('Hub does not call addresses of this server or of a private network.');
    }
}
