<?php

declare(strict_types=1);

namespace App\System;

/** Writes files so that an interruption never leaves a partial one */
final class Files
{
    public static function dir(string $dir, int $mode = 0700): string
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new \RuntimeException('system.no_write');
        }

        return $dir;
    }

    public static function put(string $file, string $data, int $mode = 0600): void
    {
        self::dir(\dirname($file));
        $tmp = $file.'.'.bin2hex(random_bytes(5)).'.tmp';
        $h = @fopen($tmp, 'xb');
        if (false === $h) {
            throw new \RuntimeException('system.no_write');
        }
        $ok = \strlen($data) === @fwrite($h, $data) && fflush($h);
        if (\function_exists('fsync')) {
            @fsync($h);
        }
        $ok = fclose($h) && $ok;
        @chmod($tmp, $mode);
        if (!$ok || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('system.no_space');
        }
        clearstatcache(true, $file);
        // PHP caches scripts for a while, on some web spaces for a minute or longer
        if (str_ends_with($file, '.php') && \function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    /** @param array<string, mixed> $data */
    public static function putJson(string $file, array $data): void { self::put($file, json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)); }

    /** @return array<string, mixed>|null */
    public static function json(string $file): ?array
    {
        $d = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return \is_array($d) ? $d : null;
    }

    /** Never follows symlinks. Returns false if time ran out. */
    public static function remove(string $path, ?float $until = null): bool
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return true;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $n) {
            if ('.' === $n || '..' === $n) {
                continue;
            }
            if (null !== $until && microtime(true) > $until || !self::remove($path.'/'.$n, $until)) {
                return false;
            }
        }
        @rmdir($path);

        return true;
    }

    /**
     * Sorted, without symlinks.
     *
     * @return list<string> paths relative to the folder
     */
    public static function all(string $dir, string $sub = ''): array
    {
        $out = [];
        foreach (is_dir($dir.$sub) ? (scandir($dir.$sub) ?: []) : [] as $n) {
            $p = $sub.'/'.$n;
            if ('.' === $n || '..' === $n || is_link($dir.$p)) {
                continue;
            }
            array_push($out, ...(is_dir($dir.$p) ? self::all($dir, $p) : [$p]));
        }

        return $out;
    }

    /**
     * Released when the request ends, even by a crash.
     *
     * @return resource|null
     */
    public static function lock(string $file, bool $wait = false)
    {
        self::dir(\dirname($file));
        $h = @fopen($file, 'c');
        if (false === $h) {
            throw new \RuntimeException('system.no_write');
        }
        if (!flock($h, $wait ? \LOCK_EX : \LOCK_EX | \LOCK_NB)) {
            fclose($h);

            return null;
        }

        return $h;
    }
}
