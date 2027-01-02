<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Calendar\Weekdays;
use App\Calendar\Workdays;
use App\Entity\Task;

final class Routine
{
    /** @param string $state federal state, for the public holidays */
    public static function occursOn(Task $t, \DateTimeImmutable $day, string $state): bool
    {
        $from = $t->getRepeatFrom();
        if (null === $from || $day < $from || (null !== $t->getRepeatUntil() && $day > $t->getRepeatUntil())) {
            return false;
        }

        return self::matches($t->getRepeat(), $from, $day, $state, $t->getWeekdays(), $t->getAssignee()?->getWorkdays() ?? [], $t->isPrivate());
    }

    /**
     * @param list<int> $weekdays several weekdays, empty = that of $from
     * @param list<int> $workdays the person's working days
     */
    public static function matches(string $repeat, \DateTimeImmutable $from, \DateTimeImmutable $day, string $state, array $weekdays, array $workdays, bool $private): bool
    {
        if (!$private && Workdays::skips($day, $repeat, $workdays, $state)) {
            return false;
        }
        $on = \in_array(Weekdays::of($day), $weekdays ?: [Weekdays::of($from)], true);

        return match ($repeat) {
            'daily' => true,
            'weekly' => $on,
            'biweekly' => $on && 0 === Weekdays::weeks($from, $day) % 2,
            // The 29th to 31st fall on the last day of shorter months
            'monthly' => (int) $day->format('j') === min((int) $from->format('j'), (int) $day->format('t')),
            default => false,
        };
    }
}
