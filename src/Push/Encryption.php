<?php

declare(strict_types=1);

namespace App\Push;

/** aes128gcm as in RFC 8188 and RFC 8291, using only OpenSSL. The push service cannot read the content. */
final class Encryption
{
    private const RECORD = 4096;

    public static function encrypt(string $plain, string $p256dh, string $auth): string
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
        if (false === $key) {
            throw new \RuntimeException('push.failed');
        }

        return self::seal($plain, self::decode($p256dh), self::decode($auth), $key, random_bytes(16));
    }

    /** With a given key and salt, so that the example values from RFC 8291 can be verified */
    public static function seal(string $plain, string $browser, string $auth, \OpenSSLAsymmetricKey $key, string $salt): string
    {
        $mine = self::point($key);
        if (65 !== \strlen($browser) || "\x04" !== $browser[0] || 16 !== \strlen($auth)) {
            throw new \InvalidArgumentException('push.bad_device');
        }
        // OpenSSL rejects points that are not on the curve here
        $secret = @openssl_pkey_derive(self::publicPem($browser), $key);
        if (false === $secret) {
            throw new \InvalidArgumentException('push.bad_device');
        }
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$browser.$mine, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($plain."\x02", 'aes-128-gcm', $cek, \OPENSSL_RAW_DATA, $nonce, $tag);
        if (false === $cipher) {
            throw new \RuntimeException('push.failed');
        }

        return $salt.pack('N', self::RECORD).\chr(\strlen($mine)).$mine.$cipher.$tag;
    }

    public static function point(\OpenSSLAsymmetricKey $key): string
    {
        $ec = (openssl_pkey_get_details($key) ?: [])['ec'] ?? throw new \RuntimeException('push.failed');

        return "\x04".str_pad($ec['x'], 32, "\0", \STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", \STR_PAD_LEFT);
    }

    public static function publicPem(string $point): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    public static function encode(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    public static function decode(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/'), true); }
}
