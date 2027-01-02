<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;

final class Recurrence
{
    private const MAX = 1000;

    /**
     * @param string $state federal state, for the public holidays
     *
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> start and end of each occurrence in the period
     */
    public static function occurrences(Event $e, \DateTimeImmutable $from, \DateTimeImmutable $to, string $state): array
    {
        $s = $e->getStartsAt();
        $stop = $e->getStart() + $e->getMinutes();
        if ('' === $e->getRepeat()) {
            return $s < $to && $e->getEndsAt() > $from ? [[$s, $e->getEndsAt()]] : [];
        }
        $until = $e->getRepeatUntil()?->setTime(23, 59, 59);
        $out = [];
        $days = ['daily' => 1, 'weekly' => 7, 'biweekly' => 14][$e->getRepeat()] ?? null;
        $i0 = 0;
        if (null !== $days && $from > $s) {
            $i0 = max(0, intdiv((int) (($from->getTimestamp() - $s->getTimestamp()) / 86400), $days) - 1) * max(1, \count($e->getWeekdays()));
        }
        for ($i = $i0; $i < $i0 + self::MAX; ++$i) {
            $occ = self::nth($s, $e->getRepeat(), $i, $e->getMonthDay(), $e->getWeekdays());
            if ($occ >= $to || (null !== $until && $occ > $until)) {
                break;
            }
            $end = $occ->setTime(0, $stop);
            if ($end > $from && !\in_array($occ->format('Y-m-d'), $e->getExdates(), true) && !self::skips($e, $occ, $state)) {
                $out[] = [$occ, $end];
            }
        }

        return $out;
    }

    public static function on(Event $e, \DateTimeImmutable $day, string $state): bool
    {
        return [] !== self::occurrences($e, $day->setTime(0, 0), $day->setTime(0, 0)->modify('+1 day'), $state);
    }

    public static function skips(Event $e, \DateTimeImmutable $day, string $state): bool
    {
        return '' !== $e->getRepeat() && !$e->isPrivate() && Workdays::skips($day, $e->getRepeat(), $e->getOwner()->getWorkdays(), $state);
    }

    /** The first day that is not left out; null if there is none */
    public static function first(Event $e, string $state): ?\DateTimeImmutable
    {
        for ($i = 0; $i < 60; ++$i) {
            $day = self::nth($e->getStartsAt(), $e->getRepeat(), $i, $e->getMonthDay(), $e->getWeekdays());
            if (null !== $e->getRepeatUntil() && $day->setTime(0, 0) > $e->getRepeatUntil()) {
                return null;
            }
            if (!self::skips($e, $day, $state)) {
                return $day;
            }
        }

        return null;
    }

    /** @return list<\DateTimeImmutable> days before $to that are left out as weekends or holidays */
    public static function skipped(Event $e, \DateTimeImmutable $to, string $state): array
    {
        $out = [];
        for ($i = 0; $i < 2 * self::MAX; ++$i) {
            $day = self::nth($e->getStartsAt(), $e->getRepeat(), $i, $e->getMonthDay(), $e->getWeekdays());
            if ($day >= $to || (null !== $e->getRepeatUntil() && $day->setTime(0, 0) > $e->getRepeatUntil())) {
                break;
            }
            if (self::skips($e, $day, $state)) {
                $out[] = $day;
            }
        }

        return $out;
    }

    /** @return list<int> the weekdays a daily or weekly series really takes place on; empty: no choice was made */
    public static function weekdays(Event $e): array
    {
        $days = $e->getWeekdays();
        if ($e->isPrivate() || ('daily' !== $e->getRepeat() && !$days)) {
            return $days;
        }
        $possible = Workdays::possible($e->getRepeat(), $e->getOwner()->getWorkdays());

        return 'daily' === $e->getRepeat() ? $possible : array_values(array_intersect($days, $possible));
    }

    /**
     * Counts from 0 and ignores skipped days.
     *
     * @param list<int> $weekdays several weekdays, including that of $s
     */
    public static function nth(\DateTimeImmutable $s, string $repeat, int $i, int $monthDay, array $weekdays = []): \DateTimeImmutable
    {
        $n = \count($weekdays);
        if ($n > 1 && ('weekly' === $repeat || 'biweekly' === $repeat)) {
            $at = (int) array_search(Weekdays::of($s), $weekdays, true) + $i;
            $days = intdiv($at, $n) * ('weekly' === $repeat ? 7 : 14) + $weekdays[$at % $n];

            return Weekdays::monday($s)->modify("+$days days");
        }

        return match ($repeat) {
            'daily' => $s->modify("+$i day"),
            'weekly' => $s->modify("+$i week"),
            'biweekly' => $s->modify('+'.(2 * $i).' week'),
            default => self::sameDay($s, 'monthly' === $repeat ? $i : 12 * $i, $monthDay),
        };
    }

    /**
     * Up to and including this day, at least one.
     *
     * @param list<int> $weekdays
     */
    public static function count(\DateTimeImmutable $s, string $repeat, int $monthDay, \DateTimeImmutable $day, array $weekdays = []): int
    {
        for ($i = 1; $i < 20000 && self::nth($s, $repeat, $i, $monthDay, $weekdays)->format('Y-m-d') <= $day->format('Y-m-d'); ++$i);

        return $i;
    }

    public static function isEmpty(Event $e, string $state): bool
    {
        return null !== $e->getRepeatUntil() && [] === self::occurrences($e, $e->getStartsAt()->setTime(0, 0), $e->getRepeatUntil()->modify('+1 day'), $state);
    }

    /** The 29th to 31st fall on the last day of shorter months, as with routines */
    private static function sameDay(\DateTimeImmutable $s, int $months, int $day): \DateTimeImmutable
    {
        $m = (int) $s->format('n') - 1 + $months;
        $first = $s->setDate((int) $s->format('Y') + intdiv($m, 12), $m % 12 + 1, 1);

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, (int) $first->format('t')));
    }
}
