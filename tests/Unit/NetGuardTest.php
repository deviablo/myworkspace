<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\NetGuard;
use PHPUnit\Framework\TestCase;

final class NetGuardTest extends TestCase
{
    public function testOnlyPublicAddresses(): void
    {
        foreach (['0.0.0.0', '10.1.2.3', '100.64.0.1', '100.127.255.255', '127.0.0.1', '169.254.169.254', '172.31.0.1', '192.0.0.8', '192.168.1.1', '198.18.0.1', '198.19.255.255', '224.0.0.1', '239.1.1.1', '255.255.255.255',
            '::', '::1', '::ffff:10.0.0.1', '::ffff:93.184.216.34', '64:ff9b::7f00:1', '2002:7f00:1::', '2001:0:1::1', '2001:db8::1', 'fc00::1', 'fd12::1', 'fe80::1', 'fec0::1', 'ff02::1', 'kein.ip', ''] as $ip) {
            self::assertFalse(NetGuard::isPublic($ip), $ip);
        }
        foreach (['93.184.216.34', '100.63.255.255', '100.128.0.1', '8.8.8.8', '2606:2800:220:1:248:1893:25c8:1946', '2a01:4f8::1'] as $ip) {
            self::assertTrue(NetGuard::isPublic($ip), $ip);
        }
        self::assertSame('2a01:4f8::1', NetGuard::publicIp('[2a01:4f8::1]'));
        $this->expectExceptionMessage('net.internal');
        NetGuard::publicIp('localhost');
    }

    public function testMailServers(): void
    {
        $say = static function (NetGuard $g, string $host, int $port, string $sec): string {
            try {
                return $g->mailServer($host, $port, $sec, NetGuard::IMAP);
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }
        };
        $g = new NetGuard(false, 'prod');
        self::assertSame(['93.184.216.34', '[2a01:4f8::1]', 'net.port', 'net.plain', 'net.internal', 'net.missing'], [
            $say($g, '93.184.216.34', 993, 'ssl'), $say($g, '2a01:4f8::1', 143, 'starttls'), $say($g, '93.184.216.34', 22, 'ssl'),
            $say($g, '93.184.216.34', 143, 'none'), $say($g, '127.0.0.1', 993, 'ssl'), $say($g, ' ', 993, 'ssl'),
        ]);
        self::assertSame('127.0.0.1', $say(new NetGuard(true, 'prod'), '127.0.0.1', 1143, 'none'), 'Own mail server in the same network');
    }
}
