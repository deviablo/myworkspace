<?php

declare(strict_types=1);

namespace App\Tasks;

/** Lets tests set a fixed day. */
final class Clock
{
    private static ?string $fixed = null;

    public static function set(?string $time): void { self::$fixed = $time; }
    public static function now(): \DateTimeImmutable { return new \DateTimeImmutable(self::$fixed ?? 'now'); }
    public static function today(): \DateTimeImmutable { return self::now()->setTime(0, 0); }

    /** Expects Y-m-d; anything else gives null */
    public static function day(mixed $v): ?\DateTimeImmutable
    {
        if (!\is_string($v) || !preg_match('/^\d{4}-\d\d-\d\d$/D', $v)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return false === $d || $d->format('Y-m-d') !== $v ? null : $d;
    }
}
