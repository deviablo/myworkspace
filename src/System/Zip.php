<?php

declare(strict_types=1);

namespace App\System;

/**
 * Reads a ZIP without an extension and allows only what belongs in a package: ordinary files in a fixed folder.
 * With symlinks, escapes using "..", duplicate names or encrypted entries nothing is unpacked.
 */
final class Zip
{
    private const FILES = 60000, TOTAL = 800_000_000;

    /** @var array<string, array{int, int, int, int, int}> name => method, checksum, compressed size, uncompressed size, offset */
    public readonly array $entries;
    /** @var resource */
    private $h;

    /**
     * @param resource $h
     * @param int      $size  only this much is read
     * @param int      $start where the ZIP begins in the file
     */
    public function __construct($h, int $size, private readonly int $start = 0)
    {
        $this->h = $h;
        fseek($h, $start + $size - min($size, 65557));
        $tail = (string) stream_get_contents($h, min($size, 65557));
        $p = strrpos($tail, "PK\x05\x06");
        if (false === $p || \strlen($tail) < $p + 22 || \strlen($tail) !== $p + 22 + unpack('v', substr($tail, $p + 20, 2))[1]) {
            throw new \RuntimeException('update.unreadable');
        }
        $e = unpack('vdisk/vstart/vhere/vall/Vsize/Voffset', substr($tail, $p + 4, 16));
        if (0 !== $e['disk'] || $e['here'] !== $e['all'] || $e['all'] > self::FILES || $e['offset'] + $e['size'] > $size) {
            throw new \RuntimeException('update.unreadable');
        }
        fseek($h, $start + $e['offset']);
        $dir = $e['size'] > 0 ? (string) stream_get_contents($h, $e['size']) : '';
        $out = $seen = [];
        $total = $at = 0;
        for ($i = 0; $i < $e['all']; ++$i) {
            if ("PK\x01\x02" !== substr($dir, $at, 4)) {
                throw new \RuntimeException('update.unreadable');
            }
            $c = unpack('vmade/vneed/vflag/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vint/Vattr/Voffset', substr($dir, $at + 4, 42));
            $name = substr($dir, $at + 46, $c['name']);
            $at += 46 + $c['name'] + $c['extra'] + $c['comment'];
            $type = $c['attr'] >> 28;
            $folder = str_ends_with($name, '/');
            $low = strtolower($name);
            // Unix type 4 = folder, 8 = file, 0 = not given; anything else is a symlink or device
            if (!self::valid($name) || !\in_array($type, $folder ? [0, 4] : [0, 8], true) || 0 !== ($c['flag'] & 0x2041) || !\in_array($c['method'], [0, 8], true) || isset($seen[$low]) || 0xFFFFFFFF === $c['size']) {
                throw new \RuntimeException('update.bad_names');
            }
            $seen[$low] = true;
            if (($total += $c['size']) > self::TOTAL) {
                throw new \RuntimeException('update.unreadable');
            }
            if (!$folder) {
                $out[$name] = [$c['method'], $c['crc'], $c['packed'], $c['size'], $c['offset']];
            }
        }
        $this->entries = $out;
    }

    public static function valid(string $name): bool
    {
        return '' !== $name && \strlen($name) < 400 && 1 === preg_match('#^(?!/)(?:(?!\.{1,2}(?:/|$))[A-Za-z0-9._@+\-~ ()&,=\[\]]+(?:/|$))+$#D', $name);
    }

    public function at(string $name): int
    {
        [$method, , $packed, $size, $offset] = $this->entries[$name];
        fseek($this->h, $this->start + $offset);
        $l = (string) fread($this->h, 30);
        if (0 !== $method || $packed !== $size || 30 !== \strlen($l) || "PK\x03\x04" !== substr($l, 0, 4)) {
            throw new \RuntimeException('update.unreadable');
        }
        $x = unpack('vname/vextra', substr($l, 26));

        return $this->start + $offset + 30 + $x['name'] + $x['extra'];
    }

    public function get(string $name, int $max = 1_000_000): ?string
    {
        if (!isset($this->entries[$name]) || $this->entries[$name][3] > $max) {
            return null;
        }
        $h = fopen('php://temp', 'w+b') ?: throw new \RuntimeException('system.no_write');
        $this->copy($name, $h);
        rewind($h);

        return (string) stream_get_contents($h);
    }

    /**
     * @return int|null number for the next call; null when everything is there
     */
    public function extract(string $prefix, string $to, int $from, float $until, int $mode = 0644): ?int
    {
        $names = array_values(array_filter(array_keys($this->entries), static fn (string $n) => str_starts_with($n, $prefix)));
        for ($i = $from, $n = \count($names); $i < $n; ++$i) {
            if ($i > $from && microtime(true) > $until) {
                return $i;
            }
            $file = $to.'/'.substr($names[$i], \strlen($prefix));
            $dir = \dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('system.no_write');
            }
            $h = @fopen($file, 'wb');
            if (false === $h) {
                throw new \RuntimeException('system.no_write');
            }
            $this->copy($names[$i], $h);
            if (!fclose($h)) {
                throw new \RuntimeException('system.no_space');
            }
            @chmod($file, $mode);
        }

        return null;
    }

    /** @param resource $to */
    private function copy(string $name, $to): void
    {
        [$method, $crc, $packed, $size, $offset] = $this->entries[$name];
        fseek($this->h, $this->start + $offset);
        $l = (string) fread($this->h, 30);
        if (30 !== \strlen($l) || "PK\x03\x04" !== substr($l, 0, 4)) {
            throw new \RuntimeException('update.unreadable');
        }
        $x = unpack('vname/vextra', substr($l, 26));
        // The name appears twice in the ZIP; both must be equal
        if ($name !== ($x['name'] > 0 ? (string) fread($this->h, $x['name']) : '')) {
            throw new \RuntimeException('update.bad_names');
        }
        fseek($this->h, $x['extra'], \SEEK_CUR);
        $z = 8 === $method ? (inflate_init(\ZLIB_ENCODING_RAW) ?: throw new \RuntimeException('update.unreadable')) : null;
        $sum = hash_init('crc32b');
        $done = 0;
        while ($packed > 0) {
            $part = (string) fread($this->h, min(65536, $packed));
            if ('' === $part) {
                throw new \RuntimeException('update.unreadable');
            }
            $packed -= \strlen($part);
            $part = null === $z ? $part : @inflate_add($z, $part, 0 === $packed ? \ZLIB_FINISH : \ZLIB_SYNC_FLUSH);
            if (false === $part || ($done += \strlen($part)) > $size) {
                throw new \RuntimeException('update.unreadable');
            }
            hash_update($sum, $part);
            if (\strlen($part) !== @fwrite($to, $part)) {
                throw new \RuntimeException('system.no_space');
            }
        }
        if ($done !== $size || hash_final($sum) !== \sprintf('%08x', $crc)) {
            throw new \RuntimeException('update.unreadable');
        }
    }
}
