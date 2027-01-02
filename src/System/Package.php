<?php

declare(strict_types=1);

namespace App\System;

/**
 * An ordinary ZIP whose comment holds the SHA-512 of everything before it, verified before the ZIP's directory is read.
 * This reveals damage, but not who built a package: that is why only an admin may install one, after confirming again.
 * The download is a second ZIP of the same kind, holding this one next to install.php in the folder "workspace".
 */
final class Package
{
    private const MARK = 'MYWS2:', ROOT = 'my-workspace/';
    public const INSIDE = 'workspace/program.dat';

    /** @param array{version: string, php: string, from: string, news: array<string, list<string>>} $info */
    private function __construct(private readonly Zip $zip, public readonly array $info) {}

    public static function open(string $file): self
    {
        // Open once and read only what was verified: anything appended in the meantime does not count
        $h = @fopen($file, 'rb') ?: throw new \RuntimeException('update.unreadable');
        $size = (int) fstat($h)['size'];
        self::verify($h, 0, $size);
        $zip = new Zip($h, $size);
        if (isset($zip->entries[self::INSIDE])) {
            $start = $zip->at(self::INSIDE);
            $size = $zip->entries[self::INSIDE][3];
            self::verify($h, $start, $size);
            $zip = new Zip($h, $size, $start);
        }
        $i = json_decode((string) $zip->get(self::ROOT.'package.json'), true);
        if (!\is_array($i) || !\is_string($i['version'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,60}$/iD', $i['version']) || !isset($zip->entries[self::ROOT.'versions/'.$i['version'].'/public/index.php'])) {
            throw new \RuntimeException('update.unreadable');
        }
        $news = [];
        foreach (['de', 'en'] as $l) {
            $news[$l] = array_values(array_filter(\is_array($i['news'][$l] ?? null) ? $i['news'][$l] : [], \is_string(...)));
        }

        return new self($zip, ['version' => $i['version'], 'php' => (string) ($i['php'] ?? '8.4'), 'from' => (string) ($i['from'] ?? '1.0.0'), 'news' => $news]);
    }

    /** @param resource $h */
    private static function verify($h, int $start, int $size): void
    {
        $len = \strlen(self::MARK) + 88;
        if ($size <= $len + 22) {
            throw new \RuntimeException('update.unreadable');
        }
        fseek($h, $start + $size - $len - 2);
        $end = (string) fread($h, $len + 2);
        // No checksum at all: usually GitHub's source code ZIP or an incomplete file
        if (pack('v', $len) !== substr($end, 0, 2) || !str_starts_with(substr($end, 2), self::MARK)) {
            throw new \RuntimeException('update.unreadable');
        }
        if (self::MARK.base64_encode(self::hash($h, $size - $len - 2, $start)) !== substr($end, 2)) {
            throw new \RuntimeException('update.damaged');
        }
    }

    public static function seal(string $file): void
    {
        $size = (int) filesize($file);
        $h = fopen($file, 'r+b') ?: throw new \RuntimeException('update.unreadable');
        fseek($h, $size - 2);
        if ("\0\0" !== fread($h, 2)) {
            throw new \RuntimeException('update.unreadable');
        }
        $sum = self::MARK.base64_encode(self::hash($h, $size - 2));
        fseek($h, $size - 2);
        fwrite($h, pack('v', \strlen($sum)).$sum);
        fclose($h);
    }

    /** @param resource $h */
    private static function hash($h, int $length, int $start = 0): string
    {
        fseek($h, $start);
        $c = hash_init('sha512');
        if ($length !== hash_update_stream($c, $h, $length)) {
            throw new \RuntimeException('update.unreadable');
        }

        return hash_final($c, true);
    }

    public function check(string $current): void
    {
        if (version_compare($this->info['version'], $current, '<=')) {
            throw new \RuntimeException('update.not_newer');
        }
        if (version_compare($current, $this->info['from'], '<')) {
            throw new \RuntimeException('update.too_old');
        }
        if (version_compare(\PHP_VERSION, $this->info['php'], '<')) {
            throw new \RuntimeException('update.php');
        }
    }

    public function files(): int { return \count($this->zip->entries); }

    /**
     * The folder gets its final name only once everything is there.
     *
     * @return int|null same as Zip::extract()
     */
    public function unpack(string $versions, int $from, float $until): ?int
    {
        $v = $this->info['version'];
        $tmp = $versions.'/.new-'.$v;
        if (0 === $from && !Files::remove($tmp, $until)) {
            return 0;
        }
        $next = $this->zip->extract(self::ROOT.'versions/'.$v.'/', $tmp, $from, $until);
        if (null !== $next) {
            return $next;
        }
        foreach ($this->zip->entries as $n => $e) {
            $f = self::ROOT.'versions/'.$v.'/';
            if (str_starts_with($n, $f) && $e[3] !== @filesize($tmp.'/'.substr($n, \strlen($f)))) {
                Files::remove($tmp);
                throw new \RuntimeException('system.failed');
            }
        }
        if (is_dir($versions.'/'.$v)) {
            rename($versions.'/'.$v, $versions.'/.old-'.$v.'-'.bin2hex(random_bytes(3))) || throw new \RuntimeException('system.no_write');
        }
        @rename($tmp, $versions.'/'.$v) || throw new \RuntimeException('system.no_write');

        return null;
    }
}
