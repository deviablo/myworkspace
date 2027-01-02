<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;

/** Anything repeated that is not private counts as work and leaves out weekends and public holidays. Single dates are free. */
final class Workdays
{
    /**
     * Daily means the person's own working days. A chosen weekday only has to be from Monday to Friday, or a weekend day they work on.
     *
     * @param list<int> $own working days of the person
     */
    public static function skips(\DateTimeImmutable $day, string $repeat, array $own, string $state): bool
    {
        return !\in_array(Weekdays::of($day), self::possible($repeat, $own), true) || Holidays::isHoliday($day, $state);
    }

    /**
     * @param list<int> $own
     *
     * @return list<int> weekdays on which something repeated can take place at all
     */
    public static function possible(string $repeat, array $own): array
    {
        $week = [0, 1, 2, 3, 4];
        if ('daily' === $repeat) {
            return $own ?: $week;
        }

        return [...$week, ...array_values(array_intersect([5, 6], $own))];
    }

    public static function state(EntityManagerInterface $em): string { return $em->find(WorkspaceSettings::class, 1)?->getHolidayState() ?? ''; }
}
