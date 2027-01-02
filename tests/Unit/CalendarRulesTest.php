<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Calendar\CalendarView;
use App\Calendar\Holidays;
use App\Calendar\Recurrence;
use App\Entity\Event;
use App\Entity\Member;
use PHPUnit\Framework\TestCase;

final class CalendarRulesTest extends TestCase
{
    public function testEasterAndMovableHolidays(): void
    {
        self::assertSame('2026-04-05', Holidays::easter(2026)->format('Y-m-d'));
        self::assertSame('2027-03-28', Holidays::easter(2027)->format('Y-m-d'));
        $nrw = Holidays::forYear(2026, 'Nordrhein-Westfalen');
        self::assertSame('good_friday', $nrw['2026-04-03']);
        self::assertSame('corpus_christi', $nrw['2026-06-04']);
        self::assertSame('all_saints', $nrw['2026-11-01']);
        self::assertArrayNotHasKey('2026-11-18', $nrw);
        self::assertSame('repentance_day', Holidays::forYear(2026, 'Sachsen')['2026-11-18']);
        self::assertArrayNotHasKey('2026-06-04', Holidays::forYear(2026, ''));
    }

    public function testRecurrence(): void
    {
        $m = new Member('Anna', 'anna', '#000000');
        $e = new Event($m, 'Jour fixe', new \DateTimeImmutable('2026-01-07 10:00'), new \DateTimeImmutable('2026-01-07 11:00'));
        $e->setRepeat('weekly');
        $occ = Recurrence::occurrences($e, new \DateTimeImmutable('2026-11-23'), new \DateTimeImmutable('2026-11-30'), '');
        self::assertCount(1, $occ);
        self::assertSame('2026-11-25 10:00', $occ[0][0]->format('Y-m-d H:i'));
        $e->addExdate('2026-11-25');
        self::assertCount(0, Recurrence::occurrences($e, new \DateTimeImmutable('2026-11-23'), new \DateTimeImmutable('2026-11-30'), ''));
        $e->setRepeatUntil(new \DateTimeImmutable('2026-06-30'));
        self::assertCount(0, Recurrence::occurrences($e, new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-12-31'), ''));
        $b = new Event($m, 'Monatsende', new \DateTimeImmutable('2026-01-31 09:00'), new \DateTimeImmutable('2026-01-31 10:00'));
        $b->setRepeat('monthly');
        $b->setPrivate(true);
        $dates = array_map(static fn ($o) => $o[0]->format('m-d'), Recurrence::occurrences($b, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-06-01'), ''));
        self::assertSame(['01-31', '02-28', '03-31', '04-30', '05-31'], $dates);
        $l = new Event($m, 'Schalttag', new \DateTimeImmutable('2024-02-29 09:00'), new \DateTimeImmutable('2024-02-29 10:00'));
        $l->setRepeat('yearly');
        $l->setPrivate(true);
        self::assertSame(['2027-02-28', '2028-02-29'], array_map(static fn ($o) => $o[0]->format('Y-m-d'), Recurrence::occurrences($l, new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2029-01-01'), '')));
    }

    public function testTimesFollowTheClockWhenItChanges(): void
    {
        // 28 March 2027: the clock jumps from 2 to 3
        $e = new Event(new Member('Anna', 'anna', '#000000'), 'Nacht', new \DateTimeImmutable('2027-03-27 01:00'), new \DateTimeImmutable('2027-03-27 04:00'));
        $e->setRepeat('daily');
        $e->setPrivate(true);
        $o = Recurrence::occurrences($e, new \DateTimeImmutable('2027-03-28'), new \DateTimeImmutable('2027-03-30'), '');
        self::assertSame(['28 01:00–04:00', '29 01:00–04:00'], array_map(static fn ($x) => $x[0]->format('d H:i').'–'.$x[1]->format('H:i'), $o));
        self::assertSame(180, $e->split(new \DateTimeImmutable('2027-03-28'), false)->getMinutes());
    }

    public function testPiecesSplitAtMidnight(): void
    {
        $d = static fn (string $s) => new \DateTimeImmutable($s);
        self::assertSame([['2027-01-12', 1320, 120], ['2027-01-13', 0, 120]], CalendarView::pieces($d('2027-01-12 22:00'), $d('2027-01-13 02:00'), $d('2027-01-11'), $d('2027-01-18')));
        self::assertSame([['2027-01-13', 0, 120]], CalendarView::pieces($d('2027-01-12 22:00'), $d('2027-01-13 02:00'), $d('2027-01-13'), $d('2027-01-14')));
        self::assertSame([['2027-01-12', 1380, 60]], CalendarView::pieces($d('2027-01-12 23:00'), $d('2027-01-13 00:00'), $d('2027-01-11'), $d('2027-01-18')));
        self::assertSame([['2027-01-12', 600, 15]], CalendarView::pieces($d('2027-01-12 10:00'), $d('2027-01-12 10:00'), $d('2027-01-11'), $d('2027-01-18')));
    }
}
