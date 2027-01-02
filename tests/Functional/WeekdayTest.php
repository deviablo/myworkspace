<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\GuestInvites;
use App\Entity\Event;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Tasks\Clock;

final class WeekdayTest extends WorkspaceTestCase
{
    private Member $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($this->anna);
    }

    /** @param array<string, mixed> $x */
    private function event(string $day, array $x): int
    {
        return $this->ok('POST', '/api/events', $x + ['title' => 'Training', 'day' => $day, 'start' => 600, 'minutes' => 60, 'repeat' => 'weekly'])['id'];
    }

    /** @return string "12 14 19", or with a different time "12@11" */
    private function days(string $what, string $from = '2027-01-11', string $to = '2027-02-01'): string
    {
        $l = $this->ok('GET', "/api/calendar?from=$from&to=$to")[$what];
        usort($l, static fn ($a, $b) => $a['day'] <=> $b['day']);

        return implode(' ', array_map(static fn ($x) => substr($x['day'], 8).(600 === $x['start'] ? '' : '@'.$x['start'] / 60), $l));
    }

    /** @param array<string, mixed> $x */
    private function routine(array $x): int
    {
        return $this->ok('POST', '/api/tasks', $x + ['title' => 'Ablage', 'minutes' => 30, 'repeat' => 'weekly', 'start' => 600])['id'];
    }

    public function testEventOnSeveralWeekdays(): void
    {
        // Created on Wednesday with Monday and Thursday chosen: the first event is on Thursday
        $id = $this->event('2027-01-13', ['days' => [3, 0]]);
        self::assertSame('14 18 21 25 28', $this->days('events'));
        self::assertSame([0, 3], $this->ok('GET', '/api/calendar?from=2027-01-14&to=2027-01-15')['events'][0]['days']);
        self::assertSame('01 05 08', $this->days('events', '2030-08-01', '2030-08-11'));
        $this->ok('DELETE', "/api/events/$id?scope=one&occ=2027-01-18");
        self::assertSame('14 21 25 28', $this->days('events'));
        $this->refused(422, 'DELETE', "/api/events/$id?scope=one&occ=2027-01-20");
        $this->ok('DELETE', "/api/events/$id?scope=following&occ=2027-01-25");
        self::assertSame('14 21', $this->days('events'));
    }

    public function testEveryOtherWeekCountsWholeWeeks(): void
    {
        $this->event('2027-01-12', ['repeat' => 'biweekly', 'days' => [1, 4]]);
        self::assertSame('12 15 26 29 09 12', $this->days('events', '2027-01-11', '2027-02-15'));
        self::assertSame('09 12 23 26', $this->days('events', '2027-02-01', '2027-03-01'));
    }

    public function testMovingOneWeekdayKeepsTheOthers(): void
    {
        $id = $this->event('2027-01-11', ['days' => [0, 3], 'until' => '2027-01-28']);
        $this->ok('DELETE', "/api/events/$id?scope=one&occ=2027-01-25");
        // Monday becomes Wednesday, Thursday stays; the skipped Monday is now the skipped Wednesday
        $this->ok('PATCH', "/api/events/$id", ['day' => '2027-01-13', 'start' => 660, 'scope' => 'following', 'occ' => '2027-01-11']);
        self::assertSame('13@11 14@11 20@11 21@11 28@11', $this->days('events', '2027-01-11', '2027-02-15'));
        $this->ok('PATCH', "/api/events/$id", ['day' => '2027-01-15', 'scope' => 'following', 'occ' => '2027-01-13']);
        self::assertSame('14@11 15@11 21@11 22@11 28@11', $this->days('events', '2027-01-11', '2027-01-29'));
        $this->ok('PATCH', "/api/events/$id", ['day' => '2027-01-21', 'scope' => 'following', 'occ' => '2027-01-14']);
        self::assertStringStartsWith('21@11 22@11 28@11', $this->days('events', '2027-01-11', '2027-02-15'));
    }

    public function testChangingTheWeekdays(): void
    {
        $id = $this->event('2027-01-11', []);
        self::assertSame([], $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-12')['events'][0]['days'], 'One day is not a selection');
        $new = $this->ok('PATCH', "/api/events/$id", ['repeat' => 'weekly', 'days' => [1, 2], 'until' => null, 'scope' => 'following', 'occ' => '2027-01-18'])['id'];
        self::assertNotSame($id, $new);
        self::assertSame('11 19 20 26 27', $this->days('events'));
        $this->ok('PATCH', "/api/events/$new", ['day' => '2027-01-21', 'days' => [5], 'repeat' => 'weekly', 'scope' => 'one', 'occ' => '2027-01-20']);
        self::assertSame('11 19 21 26 27', $this->days('events'));
        $this->ok('PATCH', "/api/events/$new", ['repeat' => 'monthly', 'until' => null, 'scope' => 'following', 'occ' => '2027-01-19']);
        self::assertSame('19 19', $this->days('events', '2027-02-01', '2027-04-01'));
        $this->event('2027-03-01', ['days' => ['x', 9, -1, [2]]]);
        self::assertSame('01 08', $this->days('events', '2027-03-01', '2027-03-12'));
    }

    public function testInvitationsNameTheWeekdays(): void
    {
        $e = $this->em()->find(Event::class, $this->event('2027-01-11', ['days' => [0, 3], 'repeat' => 'biweekly']));
        $g = static::getContainer()->get(GuestInvites::class);
        $box = new MailAccount($this->anna, MailAccount::PROTECTED, 'Anna', 'anna@example.de', 'Anna');
        self::assertStringContainsString('RRULE:FREQ=WEEKLY;INTERVAL=2;WKST=MO;BYDAY=MO,TH', $g->ics($e, $box, 'REQUEST'));
        self::assertStringContainsString('(alle 2 Wochen, Montag, Donnerstag, ohne Feiertage)', $g->when($e, 'de'));
    }

    public function testRoutineIsPlannedAtOnce(): void
    {
        $this->routine(['days' => [0, 3]]);
        self::assertSame('11 14 18 21 25 28', $this->days('slots'));
        self::assertSame([], $this->ok('GET', '/api/tasks')['own']);
        $this->routine(['title' => 'Einmal', 'repeat' => '']);
        self::assertSame(['Einmal'], array_column($this->ok('GET', '/api/tasks')['own'], 'title'));
        Clock::set('2027-01-13 09:00');
        $this->routine(['title' => 'Selten', 'repeat' => 'biweekly', 'days' => [0], 'start' => 720]);
        $s = array_filter($this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-02-08')['slots'], static fn ($x) => 'Selten' === $x['title']);
        self::assertSame(['2027-01-18', '2027-02-01'], array_column($s, 'day'));
        $this->refused(409, 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'repeat' => 'weekly', 'days' => [1], 'start' => 601]);
        $this->refused(409, 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'repeat' => 'monthly', 'day' => '2027-01-10', 'start' => 600]);
    }

    public function testMovingOneDayOrTheWholeRoutine(): void
    {
        $r = $this->routine(['days' => [0, 3]]);
        Clock::set('2027-01-20 09:00');
        $this->ok('PUT', "/api/tasks/$r/slot", ['occ' => '2027-01-25', 'day' => '2027-01-26', 'start' => 660, 'minutes' => 30]);
        self::assertSame('11 14 18 21 26@11 28', $this->days('slots'));
        $this->ok('PUT', "/api/tasks/$r/slot", ['occ' => '2027-01-28', 'day' => '2027-01-29', 'start' => 720, 'minutes' => 45, 'all' => true]);
        // The past stays, from today it is Monday and Friday at 12; the individually moved one follows too
        self::assertSame('11 14 18 22@12 25@12 29@12', $this->days('slots'));
        self::assertSame([30, 30, 30, 45, 45, 45], array_column($this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-02-01')['slots'], 'minutes'));
        $this->refused(409, 'PUT', "/api/tasks/$r/slot", ['occ' => '2027-01-22', 'day' => '2027-01-19', 'start' => 720, 'all' => true]);
        $this->ok('PATCH', "/api/tasks/$r", ['repeat' => 'weekly', 'days' => [2], 'occ' => '2027-01-22', 'start' => 600]);
        self::assertSame('11 14 18 20 27', $this->days('slots'));
        $n = $this->ok('PATCH', "/api/tasks/$r", ['repeat' => '', 'days' => [], 'occ' => '2027-01-27', 'day' => null])['id'];
        self::assertSame([$n], array_column($this->ok('GET', '/api/tasks')['own'], 'id'), 'Back in the list without a day');
        self::assertSame('11 14 18', $this->days('slots'));
        $this->ok('PATCH', "/api/tasks/$n", ['repeat' => '', 'day' => '2027-01-22', 'start' => 540]);
        self::assertSame('11 14 18 22@9', $this->days('slots'));
        $this->ok('PATCH', "/api/tasks/$n", ['repeat' => 'weekly', 'days' => [1, 4], 'day' => null, 'start' => 600]);
        self::assertSame('11 14 18 22 26 29', $this->days('slots'));
    }

    public function testEveryDayIncludesWeekendsHolidaysAndAbsences(): void
    {
        Clock::set('2027-03-24 09:00');
        $r = $this->routine(['repeat' => 'daily', 'private' => true]);
        $this->ok('POST', '/api/presence', ['from' => '2027-03-30', 'to' => '2027-03-31', 'kind' => 'away']);
        // Good Friday is the 26th, Easter Monday the 29th
        self::assertSame('24 25 26 27 28 29 30 31', $this->days('slots', '2027-03-24', '2027-04-01'));
        $this->ok('PUT', "/api/tasks/$r/slot", ['occ' => '2027-03-27', 'day' => '2027-03-28', 'start' => 660, 'minutes' => 30, 'all' => true]);
        self::assertSame('24@11 25@11 26@11 27@11 28@11', $this->days('slots', '2027-03-24', '2027-03-29'));
        $this->ok('PATCH', "/api/tasks/$r", ['private' => false, 'occ' => '2027-03-27', 'start' => 660]);
        self::assertSame('24@11 25@11', $this->days('slots', '2027-03-24', '2027-04-01'));
    }

    public function testEveryDayCanStartOnAWeekend(): void
    {
        $r = $this->ok('POST', '/api/tasks', ['title' => 'Blumen', 'minutes' => 15, 'repeat' => 'daily', 'private' => true])['id'];
        $this->ok('PUT', "/api/tasks/$r/slot", ['day' => '2027-01-16', 'start' => 600]);
        self::assertSame('16 17 18 19', $this->days('slots', '2027-01-11', '2027-01-20'));
    }

    public function testSeriesCountAsWorkUnlessPrivate(): void
    {
        // Good Friday is the 26th, Easter Monday the 29th. Starting on a Saturday means starting on Monday.
        $id = $this->event('2027-03-20', ['repeat' => 'daily']);
        self::assertSame('22 23 24 25 30 31', $this->days('events', '2027-03-15', '2027-04-01'));
        self::assertSame('2027-03-22', $this->em()->find(Event::class, $id)?->getStartsAt()->format('Y-m-d'));
        $new = $this->ok('PATCH', "/api/events/$id", ['private' => true, 'scope' => 'following', 'occ' => '2027-03-25'])['id'];
        self::assertSame('22 23 24 25 26 27 28 29 30 31', $this->days('events', '2027-03-15', '2027-04-01'));
        $this->ok('PATCH', "/api/events/$new", ['private' => false, 'scope' => 'following', 'occ' => '2027-03-27']);
        self::assertSame('22 23 24 25 26 30 31', $this->days('events', '2027-03-15', '2027-04-01'));
    }

    public function testMonthlyIsLeftOutAndSingleDaysAreFree(): void
    {
        $this->event('2027-01-31', ['repeat' => 'monthly', 'title' => 'Bericht']);
        // 31 January and 28 February are Sundays, 31 July is a Saturday
        self::assertSame('31 30 31 30 31', $this->days('events', '2027-01-01', '2027-09-01'));
        $this->event('2027-02-06', ['repeat' => '', 'title' => 'Messe']);
        self::assertSame('06', $this->days('events', '2027-02-01', '2027-02-08'));
    }

    public function testOnlyWeekendsNeedsPrivate(): void
    {
        $sat = ['title' => 'Markt', 'day' => '2027-01-16', 'start' => 600, 'minutes' => 60, 'repeat' => 'weekly'];
        $this->refused(422, 'POST', '/api/events', $sat, 'nur an Arbeitstagen');
        $id = $this->ok('POST', '/api/events', ['private' => true] + $sat)['id'];
        $this->refused(422, 'PATCH', "/api/events/$id", ['private' => false, 'scope' => 'following', 'occ' => '2027-01-16'], 'nur an Arbeitstagen');
        self::assertSame('16 23 30', $this->days('events'));
        $r = $this->routine(['days' => [5], 'private' => true]);
        $this->refused(409, 'PATCH', "/api/tasks/$r", ['private' => false], 'nur an Arbeitstagen');
        self::assertSame('16 23 30', $this->days('slots'));
        // Those who work on Saturdays have working days there
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [1, 2, 3, 4, 5]]);
        $this->ok('PATCH', "/api/events/$id", ['private' => false, 'scope' => 'following', 'occ' => '2027-01-16']);
        self::assertSame('16 23 30', $this->days('events'));
    }

    public function testPrivateTaskKeepsItsPast(): void
    {
        $r = $this->routine(['repeat' => 'daily']);
        self::assertSame('11 12 13 14 15 18 19', $this->days('slots', '2027-01-11', '2027-01-20'));
        Clock::set('2027-01-20 09:00');
        $this->ok('PATCH', "/api/tasks/$r", ['private' => true]);
        self::assertSame('11 12 13 14 15 18 19 20 21 22 23 24', $this->days('slots', '2027-01-11', '2027-01-25'));
        $this->ok('PATCH', "/api/tasks/$r", ['private' => false]);
        self::assertSame('11 12 13 14 15 18 19 20 21 22', $this->days('slots', '2027-01-11', '2027-01-25'));
    }

    public function testGuestsGetTheSameDays(): void
    {
        $e = $this->em()->find(Event::class, $this->event('2027-03-22', ['repeat' => 'daily']));
        $box = new MailAccount($this->anna, MailAccount::PROTECTED, 'Anna', 'anna@example.de', 'Anna');
        $cal = \Sabre\VObject\Reader::read(static::getContainer()->get(GuestInvites::class)->ics($e, $box, 'REQUEST'));
        self::assertInstanceOf(\Sabre\VObject\Component\VCalendar::class, $cal);
        $days = [];
        foreach ($cal->expand(new \DateTime('2027-03-15'), new \DateTime('2027-04-01'))->select('VEVENT') as $x) {
            $days[] = $x->DTSTART->getDateTime()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d');
        }
        self::assertSame('22 23 24 25 30 31', implode(' ', $days));
    }

    public function testEveryDayMeansYourOwnWorkingDays(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 2, 5]]);
        $this->routine(['repeat' => 'daily']);
        self::assertSame('11 13 16 18 20 23 25 27 30', $this->days('slots'));
        Clock::set('2027-01-19 09:00');
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [1, 3]]);
        self::assertSame('11 13 16 18 19 21 26 28', $this->days('slots'));
    }
}
