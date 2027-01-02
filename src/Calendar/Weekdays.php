<?php

declare(strict_types=1);

namespace App\Calendar;

/** Selected weekdays of a repetition, 0 = Monday. Stored as "0,3"; empty means the weekday of the first occurrence. */
final class Weekdays
{
    /** @return list<int> sorted, without invalid values */
    public static function clean(mixed $days): array
    {
        $out = [];
        foreach (\is_array($days) ? $days : [] as $d) {
            if (\is_int($d) && $d >= 0 && $d <= 6) {
                $out[$d] = $d;
            }
        }
        sort($out);

        return $out;
    }

    /** @return list<int> */
    public static function read(string $stored): array { return '' === $stored ? [] : array_map('intval', explode(',', $stored)); }

    /** @param list<int> $days */
    public static function write(array $days): string { return implode(',', $days); }

    public static function of(\DateTimeImmutable $day): int { return (int) $day->format('N') - 1; }

    public static function monday(\DateTimeImmutable $day): \DateTimeImmutable { return $day->modify('-'.self::of($day).' days'); }

    public static function weeks(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $d = self::monday($from->setTime(0, 0))->diff(self::monday($to->setTime(0, 0)));

        return intdiv((int) $d->days, 7) * ($d->invert ? -1 : 1);
    }

    /**
     * @param list<int> $days
     *
     * @return list<int>
     */
    public static function swap(array $days, int $from, int $to): array
    {
        return self::clean(array_map(static fn (int $d) => $d === $from ? $to : $d, $days));
    }
}
