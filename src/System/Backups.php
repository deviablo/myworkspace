<?php

declare(strict_types=1);

namespace App\System;

final class Backups
{
    public const KEEP = 30;
    public const DAYS = 30;

    public function __construct(private readonly Paths $paths) {}

    /** @param 'night'|'update'|'safety' $kind */
    public function name(string $kind): string
    {
        return $this->paths->backups().'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(2)).'-'.$kind.'.wsb';
    }

    /**
     * Newest first.
     *
     * @return list<array{id: string, kind: string, at: string, size: int}>
     */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->paths->backups().'/*.wsb') ?: [] as $f) {
            if (preg_match('/^(\d{8}-\d{6})-[a-f0-9]{4}-(night|update|safety)$/D', $id = basename($f, '.wsb'), $m)) {
                $out[] = ['id' => $id, 'kind' => $m[2], 'at' => (\DateTimeImmutable::createFromFormat('!Ymd-His', $m[1], new \DateTimeZone('UTC')) ?: throw new \LogicException())->format(\DATE_ATOM), 'size' => (int) filesize($f)];
            }
        }
        usort($out, static fn ($a, $b) => strcmp($b['id'], $a['id']));

        return $out;
    }

    public function file(string $id): ?string
    {
        return \in_array($id, array_column($this->list(), 'id'), true) ? $this->paths->backups().'/'.$id.'.wsb' : null;
    }

    /** @param list<string> $keep ids still needed, e.g. for the way back */
    public function prune(array $keep = []): void
    {
        $nights = 0;
        foreach ($this->list() as $b) {
            $old = 'night' === $b['kind'] ? ++$nights > self::KEEP : strtotime($b['at']) < time() - self::DAYS * 86400;
            if ($old && !\in_array($b['id'], $keep, true)) {
                @unlink($this->paths->backups().'/'.$b['id'].'.wsb');
            }
        }
    }

    public function secret(): string
    {
        $f = $this->paths->keys().'/backup.key';
        if (!is_file($f)) {
            Files::put($f, base64_encode(random_bytes(32)));
        }

        return (string) base64_decode(trim((string) file_get_contents($f)), true);
    }

    /** Removes leftovers of aborted runs; without a job, only the nightly run in progress still needs its partial backup */
    public function tidy(?string $running): void
    {
        foreach (glob($this->paths->backups().'/*.part') ?: [] as $f) {
            if ($f !== $running && filemtime($f) < time() - 3600) {
                @unlink($f);
            }
        }
    }

    /** Estimated from the last backup and today's files */
    public function room(): bool
    {
        $free = Host::free(is_dir($this->paths->data) ? $this->paths->data : \dirname($this->paths->data));
        if (null === $free) {
            return true;
        }
        $files = 0;
        foreach (Dump::DIRS as $d) {
            foreach (Files::all($this->paths->data, '/'.$d) as $f) {
                $files += (int) @filesize($this->paths->data.$f);
            }
        }

        return $free > 50_000_000 + max(2 * ($this->list()[0]['size'] ?? 0), (int) (1.2 * $files));
    }
}
