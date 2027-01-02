<?php

declare(strict_types=1);

namespace App\System;

/**
 * Encrypted file made of many small chunks. It can be written and read over several requests without ever being in memory as a whole.
 * Each chunk is encrypted and authenticated on its own; reordering, gaps and truncation are detected.
 *
 * Header: magic, kind (1 = workspace key, 2 = password), salt, cost of the key derivation.
 * Chunk: type (1 character), length, nonce, content (XChaCha20-Poly1305); the header and the running number are authenticated too.
 */
final class Vault
{
    public const SERVER = 1, PASSWORD = 2;
    private const MAGIC = "MYWSB\x01", HEAD = 31, MAX = 16_777_216;
    /** Argon2id with 64 MB: slow for attackers, yet still possible on small web spaces */
    private const OPS = 4, MEM = 65536;

    /** @param resource $h */
    private function __construct(private $h, private readonly string $key, private readonly string $ad, public int $index, public int $offset) {}

    /** @return string header of a new file */
    public static function header(int $kind): string
    {
        return self::MAGIC.\chr($kind).random_bytes(16).pack('NN', self::PASSWORD === $kind ? self::OPS : 0, self::PASSWORD === $kind ? self::MEM : 0);
    }

    public static function key(string $header, #[\SensitiveParameter] string $secret): string
    {
        [$kind, $salt, $ops, $mem] = self::parse($header);
        if (self::SERVER === $kind) {
            return sodium_crypto_generichash("workspace-backup\0".$salt, $secret, 32);
        }
        // Files from elsewhere must not demand an arbitrarily expensive computation
        if ($ops < 1 || $ops > 10 || $mem < 8192 || $mem > 262144) {
            throw new \InvalidArgumentException('backup.unreadable');
        }

        return sodium_crypto_pwhash(32, $secret, $salt, $ops, $mem * 1024, \SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    public static function kind(string $file): int
    {
        return self::parse((string) @file_get_contents($file, false, null, 0, self::HEAD))[0];
    }

    /** Continues after the last complete chunk; a partial one behind it is dropped */
    public static function append(string $file, string $key, int $index, int $offset): self
    {
        $h = @fopen($file, 'c+b');
        if (false === $h) {
            throw new \RuntimeException('system.no_write');
        }
        $header = (string) fread($h, self::HEAD);
        if (self::HEAD > $offset || !ftruncate($h, $offset) || 0 !== fseek($h, $offset)) {
            throw new \RuntimeException('system.no_write');
        }

        return new self($h, $key, hash('sha256', $header, true), $index, $offset);
    }

    public static function read(string $file, string $key, int $index = 0, int $offset = self::HEAD): self
    {
        $h = @fopen($file, 'rb');
        if (false === $h) {
            throw new \RuntimeException('backup.missing');
        }
        $header = (string) fread($h, self::HEAD);
        self::parse($header);
        fseek($h, $offset);

        return new self($h, $key, hash('sha256', $header, true), $index, $offset);
    }

    public static function create(string $file, string $header): int
    {
        Files::put($file, $header);

        return self::HEAD;
    }

    public function add(string $type, string $data): void
    {
        $nonce = random_bytes(24);
        $c = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($data, $this->ad.pack('J', $this->index).$type, $nonce, $this->key);
        $out = $type.pack('N', \strlen($c)).$nonce.$c;
        if (\strlen($out) !== @fwrite($this->h, $out)) {
            throw new \RuntimeException('system.no_space');
        }
        $this->offset += \strlen($out);
        ++$this->index;
    }

    public function flush(): void
    {
        if (!fflush($this->h)) {
            throw new \RuntimeException('system.no_space');
        }
        if (\function_exists('fsync')) {
            @fsync($this->h);
        }
    }

    /** @return array{string, string}|null type and content; null at the end of the file */
    public function next(): ?array
    {
        $head = (string) fread($this->h, 29);
        if ('' === $head) {
            return null;
        }
        $n = 29 === \strlen($head) ? unpack('N', substr($head, 1, 4))[1] : 0;
        if ($n < 16 || $n > self::MAX) {
            throw new \RuntimeException('backup.damaged');
        }
        $c = '';
        while (\strlen($c) < $n && '' !== ($part = (string) fread($this->h, $n - \strlen($c)))) {
            $c .= $part;
        }
        $data = \strlen($c) === $n ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($c, $this->ad.pack('J', $this->index).$head[0], substr($head, 5), $this->key) : false;
        if (false === $data) {
            // Even the first chunk does not match: almost always the wrong password
            throw new \RuntimeException(0 === $this->index ? 'backup.wrong_password' : 'backup.damaged');
        }
        $this->offset += 29 + $n;
        ++$this->index;

        return [$head[0], $data];
    }

    /** @return array{int, string, int, int} */
    private static function parse(string $h): array
    {
        if (self::HEAD !== \strlen($h) || !str_starts_with($h, self::MAGIC) || !\in_array(\ord($h[6]), [self::SERVER, self::PASSWORD], true)) {
            throw new \InvalidArgumentException('backup.unreadable');
        }
        $n = unpack('Nops/Nmem', substr($h, 23));

        return [\ord($h[6]), substr($h, 7, 16), $n['ops'], $n['mem']];
    }

    public function __destruct()
    {
        if (\is_resource($this->h)) {
            fclose($this->h);
        }
    }
}
