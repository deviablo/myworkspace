<?php

declare(strict_types=1);

namespace App\Push;

use App\Install\InstallState;

/**
 * Identifies the workspace to the push services (VAPID, RFC 8292).
 * If the key in var/keys is lost, devices register again the next time they are opened.
 */
final class Vapid
{
    public function __construct(private readonly InstallState $state) {}

    public function publicKey(): string { return Encryption::encode(Encryption::point($this->key())); }

    /** @param string $contact the workspace's address, services require one */
    public function header(string $endpoint, string $contact, ?int $now = null): string
    {
        $u = parse_url($endpoint);
        $claims = ['aud' => 'https://'.($u['host'] ?? ''), 'exp' => ($now ?? time()) + 43200, 'sub' => $contact];
        $data = Encryption::encode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'.Encryption::encode((string) json_encode($claims, \JSON_UNESCAPED_SLASHES));
        $der = '';
        if (!openssl_sign($data, $der, $this->key(), \OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('push.failed');
        }

        return 'vapid t='.$data.'.'.Encryption::encode(self::raw($der)).', k='.$this->publicKey();
    }

    /** OpenSSL returns the signature as DER, but the two numbers of 32 bytes each are needed */
    private static function raw(string $der): string
    {
        $r = substr($der, 4, \ord($der[3]));
        $s = substr($der, 6 + \ord($der[3]), \ord($der[5 + \ord($der[3])]));

        return str_pad(ltrim($r, "\0"), 32, "\0", \STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", \STR_PAD_LEFT);
    }

    private function key(): \OpenSSLAsymmetricKey
    {
        $f = $this->state->keyDir().'/push.key';
        if (!is_file($f)) {
            if (!is_dir($this->state->keyDir())) {
                mkdir($this->state->keyDir(), 0700, true);
            }
            $pem = '';
            $new = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
            if (false === $new || !openssl_pkey_export($new, $pem)) {
                throw new \RuntimeException('push.failed');
            }
            // If two devices ask at the same time, the first key wins; a half-written file can never be read
            $tmp = $f.'.'.bin2hex(random_bytes(6));
            file_put_contents($tmp, $pem);
            chmod($tmp, 0600);
            if (!@link($tmp, $f) && !is_file($f)) {
                rename($tmp, $f);
            }
            @unlink($tmp);
            clearstatcache(true, $f);
        }

        return openssl_pkey_get_private((string) file_get_contents($f)) ?: throw new \RuntimeException('push.failed');
    }
}
