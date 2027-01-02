<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Protects against connections into the internal network (SSRF): calendar subscriptions and mail servers may only use public addresses.
 * For a VPS with its own mail server, WORKSPACE_ALLOW_INTERNAL_MAIL=1 allows it for mail, then also other ports and no encryption.
 */
final class NetGuard
{
    public function __construct(
        #[Autowire('%env(bool:default::WORKSPACE_ALLOW_INTERNAL_MAIL)%')] private readonly ?bool $allowInternalMail = false,
        #[Autowire('%kernel.environment%')] private readonly string $env = 'prod',
    ) {}

    /** IPv4 ranges not assigned to the public internet; for IPv6 only 2000::/3 is public, except these within it */
    private const CLOSED = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3',
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];
    public const IMAP = [143, 993];
    public const SMTP = [25, 465, 587];

    public static function isPublic(string $ip): bool
    {
        return false !== filter_var($ip, FILTER_VALIDATE_IP) && (!str_contains($ip, ':') || IpUtils::checkIp($ip, '2000::/3')) && !IpUtils::checkIp($ip, self::CLOSED);
    }

    /**
     * Public IP of the host, or an exception with a key from translations/.
     * The connection then uses exactly this address, otherwise the name could point elsewhere on the second lookup.
     */
    public static function publicIp(string $host): string
    {
        $host = trim($host, '[] ');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $six = \function_exists('dns_get_record') ? @dns_get_record($host, \DNS_AAAA) : false;
            $ips = [...(gethostbynamel($host) ?: []), ...array_column($six ?: [], 'ipv6')];
        }
        if (!$ips) {
            throw new \RuntimeException('net.unknown');
        }
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                throw new \RuntimeException('net.internal');
            }
        }

        return $ips[0];
    }

    /**
     * @param list<int> $ports
     *
     * @return string address the workspace connects to
     */
    public function mailServer(string $host, int $port, string $security, array $ports): string
    {
        $host = trim($host);
        if ('demo' === $host && 'prod' !== $this->env) {
            return $host;
        }
        if ('' === $host) {
            throw new \RuntimeException('net.missing');
        }
        if ($this->allowInternalMail) {
            return $host;
        }
        $ip = self::publicIp($host);
        if (!\in_array($port, $ports, true)) {
            throw new \RuntimeException('net.port');
        }
        if (!\in_array($security, ['ssl', 'starttls'], true)) {
            throw new \RuntimeException('net.plain');
        }

        return str_contains($ip, ':') ? '['.$ip.']' : $ip;
    }
}
