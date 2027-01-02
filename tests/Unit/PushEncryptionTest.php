<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Install\InstallState;
use App\Push\Courier;
use App\Push\Encryption;
use App\Push\Vapid;
use App\Tests\Support\PushBrowser;
use PHPUnit\Framework\TestCase;

final class PushEncryptionTest extends TestCase
{
    /** Example from RFC 8291, section 5 */
    public function testMatchesTheExampleFromTheStandard(): void
    {
        $as = PushBrowser::key('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw', 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $body = Encryption::seal('When I grow up, I want to be a watermelon', Encryption::decode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'), Encryption::decode('BTBZMqHH6r4Tts7J_aSIgg'), $as, Encryption::decode('DGv6ra1nlYgDCS1FRnbzlw'));
        self::assertSame('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN', Encryption::encode($body));
    }

    public function testOnlyTheBrowserCanReadIt(): void
    {
        $b = new PushBrowser();
        $one = Encryption::encrypt('Grüße', $b->p256dh, $b->auth);
        self::assertSame('Grüße', $b->read($one));
        self::assertNotSame($one, Encryption::encrypt('Grüße', $b->p256dh, $b->auth), 'A new key every time');
        $this->expectException(\InvalidArgumentException::class);
        Encryption::encrypt('x', Encryption::encode("\x04".str_repeat('a', 64)), $b->auth);
    }

    public function testSignatureForTheService(): void
    {
        $dir = sys_get_temp_dir().'/ws-push-'.bin2hex(random_bytes(4));
        $state = new InstallState($dir, $dir, 'test');
        $v = new Vapid($state);
        self::assertSame(1, preg_match('/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $v->header('https://web.push.apple.com/abc', 'https://ws.example', 1000), $m));
        self::assertSame($v->publicKey(), $m[4]);
        self::assertSame(['aud' => 'https://web.push.apple.com', 'exp' => 44200, 'sub' => 'https://ws.example'], json_decode(Encryption::decode($m[2]), true));
        $sig = Encryption::decode($m[3]);
        self::assertSame(64, \strlen($sig));
        // Back to DER so that OpenSSL can verify it
        $int = static function (string $n): string { $n = ltrim($n, "\0"); $n = \ord($n[0]) > 127 ? "\0".$n : $n; return "\x02".\chr(\strlen($n)).$n; };
        $seq = $int(substr($sig, 0, 32)).$int(substr($sig, 32));
        self::assertSame(1, openssl_verify($m[1].'.'.$m[2], "\x30".\chr(\strlen($seq)).$seq, Encryption::publicPem(Encryption::decode($m[4])), \OPENSSL_ALGO_SHA256));
        self::assertSame(0600, fileperms($state->keyDir().'/push.key') & 0777);
        self::assertSame($m[4], (new Vapid($state))->publicKey(), 'The key stays');
    }

    public function testOnlyKnownServices(): void
    {
        foreach (['https://fcm.googleapis.com/fcm/send/abc:x-_1', 'https://web.push.apple.com/QOx', 'https://wns2-db5p.notify.windows.com/w/?token=a%2b', 'https://updates.push.services.mozilla.com/wpush/v2/gAAA'] as $ok) {
            self::assertTrue(Courier::allowed($ok), $ok);
        }
        foreach (['http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://10.0.0.1/x', 'https://localhost/x', 'https://[::1]/x', 'https://evil.example/fcm.googleapis.com', 'https://fcm.googleapis.com.evil.example/x', 'https://evilfcm.googleapis.com/x',
            'https://fcm.googleapis.com@evil.example/x', 'https://fcm.googleapis.com:8080/x', 'https://evil.example#fcm.googleapis.com/x', 'https://evil.example\\.push.apple.com/x', 'https://push.apple.com.evil.example/x', "https://fcm.googleapis.com/x\nHost: y", 'https://fcm.googleapis.com', 'file:///etc/passwd', '', 'https://fcm.googleapis.com/'.str_repeat('a', 1200)] as $bad) {
            self::assertFalse(Courier::allowed($bad), $bad);
        }
    }
}
