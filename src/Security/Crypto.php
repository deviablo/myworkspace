<?php

declare(strict_types=1);

namespace App\Security;

/** Encrypts secrets with a key file outside the database (app.key); the database alone is not enough to decrypt. */
final class Crypto
{
    private static ?string $key = null;
    private static string $keyFile = '';

    public static function configure(string $keyFile): void
    {
        self::$keyFile = $keyFile;
        self::$key = null;
    }

    public static function keyExists(): bool
    {
        return is_file(self::$keyFile);
    }

    public static function createKey(): void
    {
        if (self::keyExists()) {
            return;
        }
        $dir = \dirname(self::$keyFile);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('system.no_write');
        }
        file_put_contents(self::$keyFile, sodium_bin2base64(sodium_crypto_secretbox_keygen(), SODIUM_BASE64_VARIANT_ORIGINAL));
        chmod(self::$keyFile, 0600);
    }

    public static function encrypt(string $plain): string
    {
        // Large mails: only one intermediate stage is in memory while the next is created
        $raw = $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $raw .= sodium_crypto_secretbox($plain, $nonce, self::key());
        unset($plain);

        return sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    public static function decrypt(string $cipher): string
    {
        $raw = sodium_base642bin($cipher, SODIUM_BASE64_VARIANT_ORIGINAL);
        unset($cipher);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $raw = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($raw, $nonce, self::key());
        if (false === $plain) {
            throw new \RuntimeException('Decryption failed.');
        }

        return $plain;
    }

    private static function key(): string
    {
        if (null === self::$key) {
            if (!self::keyExists()) {
                throw new \RuntimeException('Key file is missing.');
            }
            self::$key = sodium_base642bin(trim((string) file_get_contents(self::$keyFile)), SODIUM_BASE64_VARIANT_ORIGINAL);
        }

        return self::$key;
    }
}
