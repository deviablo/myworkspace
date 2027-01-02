<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Push\Encryption;

/** Creates a push subscription and can read what was encrypted for it. */
final class PushBrowser
{
    public readonly string $endpoint;
    public readonly string $p256dh;
    public readonly string $auth;
    private readonly \OpenSSLAsymmetricKey $key;

    public function __construct(string $host = 'fcm.googleapis.com')
    {
        $this->endpoint = 'https://'.$host.'/fcm/send/'.bin2hex(random_bytes(8));
        $this->key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]) ?: throw new \RuntimeException();
        $this->p256dh = Encryption::encode(Encryption::point($this->key));
        $this->auth = Encryption::encode(random_bytes(16));
    }

    /** Private key from the numbers of a published example */
    public static function key(string $d, string $point): \OpenSSLAsymmetricKey
    {
        $der = hex2bin('30770201010420').Encryption::decode($d).hex2bin('a00a06082a8648ce3d030107a144034200').Encryption::decode($point);

        return openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n") ?: throw new \RuntimeException();
    }

    /** @return array<string, mixed> */
    public function subscription(): array { return ['endpoint' => $this->endpoint, 'keys' => ['p256dh' => $this->p256dh, 'auth' => $this->auth]]; }

    public function read(string $body): string
    {
        $salt = substr($body, 0, 16);
        $as = substr($body, 21, \ord($body[20]));
        $rest = substr($body, 21 + \ord($body[20]));
        $secret = (string) openssl_pkey_derive(Encryption::publicPem($as), $this->key);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".Encryption::decode($this->p256dh).$as, Encryption::decode($this->auth));
        $plain = openssl_decrypt(substr($rest, 0, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt), \OPENSSL_RAW_DATA, hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt), substr($rest, -16));

        return false === $plain ? throw new \RuntimeException('Not for this browser') : rtrim($plain, "\x02");
    }
}
