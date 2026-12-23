<?php

namespace App\Support;

use App\Exceptions\AddressNotAllowed;
use App\Models\User;
use App\ValidationRules\PublicUrlRule;
use App\ValidationRules\RestrictedIPAddressesRule;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\UriComparator;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Decides which addresses Vito itself may contact for a connection whose address a user chose,
 * and pins the request to the checked address so that a second DNS lookup cannot change it.
 */
class OutboundAddress
{
    private const array PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7'];

    private const array NEVER_ALLOWED = [
        '0.0.0.0/8', '169.254.0.0/16', '100.100.100.200/32', '168.63.129.16/32', '192.0.0.0/24',
        'fe80::/10', 'fd00:ec2::/32', 'fd20:ce::254/128', 'fd00:c1::a9fe:a9fe/128', '::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2001::/32', '2002::/16',
    ];

    private const string UNREACHABLE = '192.0.2.1';

    public function __construct(private readonly ?User $owner, private readonly bool $publicOnly = false) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AddressNotAllowed
     * @throws ConnectionException
     */
    public function httpOptions(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');

        if (! in_array($scheme, ['http', 'https'], true) || preg_match('/^[a-z0-9._:-]+$/i', $host) !== 1 || isset($parts['user'])) {
            throw AddressNotAllowed::because(__('The address must be a full http or https URL without a user name.'));
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $addresses = $this->resolve($host, $port, $this->usesProxy($scheme));

        return [
            'allow_redirects' => ['on_redirect' => $this->refuseOtherOrigin(...)],
            ...(Cidr::isValidAddress($host) ? [] : ['curl' => [CURLOPT_RESOLVE => [
                $host.':'.$port.':'.implode(',', array_map(fn (string $ip): string => Cidr::isV6($ip) ? '['.$ip.']' : $ip, $addresses)),
            ]]]),
        ];
    }

    /**
     * @return non-empty-list<string>
     *
     * @throws AddressNotAllowed
     * @throws ConnectionException
     */
    public function resolve(string $host, int $port, bool $viaProxy = false): array
    {
        $host = trim($host, '[]');
        $addresses = Cidr::isValidAddress($host) ? [$host] : app(HostResolver::class)->addresses($host);

        if ($addresses === []) {
            return $viaProxy ? [self::UNREACHABLE] : throw new ConnectionException('The host name could not be resolved.');
        }

        foreach ($addresses as $address) {
            $this->check($address, $port);
        }

        return $addresses;
    }

    public static function isNeverAllowed(string $ip): bool
    {
        return self::contains(self::NEVER_ALLOWED, $ip) || ($ip !== '::1' && Cidr::contains('::/96', $ip));
    }

    private function check(string $address, int $port): void
    {
        $ip = Cidr::network($address);

        if (self::isNeverAllowed($ip)) {
            throw AddressNotAllowed::because(__('This address cannot be used.'));
        }

        $trusted = config('core.allow_private_networks') || $this->owner?->isAdmin();
        $endpoint = Cidr::endpoint($ip, $port);

        if (! in_array($endpoint, config('core.allowed_local_addresses'), true)) {
            $own = $ip === '::1' || Cidr::contains('127.0.0.0/8', $ip) || in_array($ip, app(HostResolver::class)->ownAddresses(), true);
            $private = self::contains(self::PRIVATE_NETWORKS, $ip);

            if ($own || RestrictedIPAddressesRule::isRestricted($ip) || ($private ? $this->publicOnly : ! PublicUrlRule::isPublic($ip))) {
                throw AddressNotAllowed::because(__(':reason An instance admin can allow it by adding :endpoint to ALLOWED_LOCAL_ADDRESSES.', [
                    'reason' => $own ? __('This address belongs to the Vito host itself.') : __('This address is not public.'),
                    'endpoint' => $trusted ? $endpoint : __('its IP address and port'),
                ]));
            }

            if (! $private) {
                return;
            }
        }

        if (! $trusted) {
            throw AddressNotAllowed::because(__('This address is in a private network. An instance admin can allow private networks with ALLOW_PRIVATE_NETWORKS.'));
        }
    }

    private function refuseOtherOrigin(RequestInterface $request, ResponseInterface $response, UriInterface $target): void
    {
        if (UriComparator::isCrossOrigin($request->getUri(), $target)) {
            throw AddressNotAllowed::because(__('The server redirects to :url. Use that address instead.', [
                'url' => $target->getScheme().'://'.$target->getAuthority(),
            ]));
        }
    }

    private function usesProxy(string $scheme): bool
    {
        return isset((new Client)->getConfig('proxy')[$scheme]);
    }

    /**
     * @param  array<int, string>  $networks
     */
    private static function contains(array $networks, string $ip): bool
    {
        return array_any($networks, fn (string $network): bool => Cidr::contains($network, $ip));
    }
}
