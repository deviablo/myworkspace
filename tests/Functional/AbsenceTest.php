<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\Booking;
use App\Entity\BookingLink;
use App\Entity\Member;

final class AbsenceTest extends WorkspaceTestCase
{
    private Member $anna;
    private Member $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->ben = $this->member('ben');
        $this->client->loginUser($this->anna);
    }

    private function put(int $start, int $minutes, string $day = '2027-01-12'): int
    {
        return $this->ok('POST', '/api/absences', ['day' => $day, 'start' => $start, 'minutes' => $minutes])['id'];
    }

    /** @return array<string, mixed> */
    private function calendar(string $with = ''): array
    {
        return $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18'.$with);
    }

    /** @return list<array{int, int}> start and duration on Tuesday */
    private function mine(): array
    {
        return array_map(static fn ($a) => [$a['start'], $a['minutes']], $this->calendar()['absences']);
    }

    private function whole(bool $set): void
    {
        $this->ok('POST', '/api/presence', ['kind' => 'away', 'from' => '2027-01-12', 'to' => '2027-01-12', 'set' => $set]);
    }

    public function testAddChangeAndDelete(): void
    {
        $id = $this->put(600, 60);
        self::assertSame([[600, 60]], $this->mine());
        $this->ok('PATCH', "/api/absences/$id", ['day' => '2027-01-13', 'start' => 660, 'minutes' => 90]);
        self::assertSame([['id' => $id, 'day' => '2027-01-13', 'start' => 660, 'minutes' => 90, 'kind' => 'away']], $this->calendar()['absences']);
        $this->ok('DELETE', "/api/absences/$id");
        self::assertSame([], $this->mine());
    }

    public function testOverlappingTimesBecomeOne(): void
    {
        $this->put(600, 60);
        $this->put(780, 60);
        $this->put(900, 60);
        $this->put(630, 150);
        self::assertSame([[600, 240], [900, 60]], $this->mine());
    }

    public function testWholeDayComesFirstAndHoursComeBack(): void
    {
        $id = $this->put(600, 60);
        $this->whole(true);
        $this->refused(422, 'POST', '/api/absences', ['day' => '2027-01-12', 'start' => 900, 'minutes' => 60]);
        $this->client->loginUser($this->ben);
        self::assertSame([], $this->calendar('&with='.$this->anna->getId())['others'], 'The whole day is already shown at the day');
        $this->client->loginUser($this->anna);
        $this->whole(false);
        self::assertSame([['id' => $id, 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60, 'kind' => 'away']], $this->calendar()['absences']);
        self::assertSame(0, $this->ok('GET', '/api/settings/calendar')['year']['away'], 'Only whole days are counted');
    }

    public function testOthersSeeAwayAndNothingElse(): void
    {
        $id = $this->put(600, 60);
        $this->client->loginUser($this->ben);
        $c = $this->calendar('&with='.$this->anna->getId());
        self::assertSame([], $c['absences']);
        self::assertSame([['who' => $this->anna->getId(), 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60, 'title' => null, 'busy' => true, 'away' => true]], $c['others']);
        $ask = fn (int $start) => $this->ok('GET', "/api/availability?day=2027-01-12&start=$start&minutes=30&skip=0");
        self::assertSame([['id' => $this->anna->getId(), 'why' => 'away']], $ask(615));
        self::assertSame([], $ask(570));
        self::assertSame([], $ask(660));
        $this->refused(404, 'PATCH', "/api/absences/$id", ['day' => '2027-01-12', 'start' => 0, 'minutes' => 60]);
        $this->refused(404, 'DELETE', "/api/absences/$id");
        $this->ok('POST', '/api/absences', ['day' => '2027-01-13', 'start' => 600, 'minutes' => 60]);
        $bens = $this->calendar()['absences'][0]['id'];
        $this->client->loginUser($this->anna);
        $this->refused(404, 'DELETE', "/api/absences/$bens");
    }

    public function testBookingLinksAreClosedInThatTime(): void
    {
        $this->anna->setWorkHours(9 * 60, 11 * 60);
        $l = new BookingLink($this->anna);
        $l->setTitle('Gespräch');
        $l->setDuration(30);
        $l->setLead(0);
        $this->em()->persist($l);
        $this->em()->flush();
        $slots = fn () => static::getContainer()->get(Booking::class)->slots($l)['2027-01-12'] ?? null;
        $before = $slots();
        self::assertContains('09:30', $before);
        $id = $this->put(540, 60);
        self::assertSame(['10:00', '10:30'], $slots());
        $this->ok('DELETE', "/api/absences/$id");
        self::assertSame($before, $slots());
    }

    /** @return string "480-600 home" per entry */
    private function both(string $day = '2027-01-12'): string
    {
        return implode(', ', array_map(static fn ($a) => $a['start'].'-'.($a['start'] + $a['minutes']).' '.$a['kind'], array_filter($this->calendar()['absences'], static fn ($a) => $a['day'] === $day)));
    }

    /** @param array<string, mixed> $x */
    private function home(int $start, int $minutes, array $x = []): int
    {
        return $this->ok('POST', '/api/absences', $x + ['day' => '2027-01-12', 'start' => $start, 'minutes' => $minutes, 'kind' => 'home'])['id'];
    }

    public function testHomeAndAwayShareTheDay(): void
    {
        $this->home(480, 240);
        $a = $this->put(540, 60);
        self::assertSame('480-540 home, 540-600 away, 600-720 home', $this->both());
        // Moved: the other kind gives way, adjacent entries of the same kind merge
        $this->ok('PATCH', "/api/absences/$a", ['day' => '2027-01-12', 'start' => 480, 'minutes' => 60]);
        self::assertSame('480-540 away, 600-720 home', $this->both());
        $this->home(420, 180);
        self::assertSame('420-720 home', $this->both());
    }

    public function testHomeIsOpenForAppointmentsAndColleaguesSeeTheTime(): void
    {
        $this->home(480, 240);
        $this->client->loginUser($this->ben);
        $c = $this->calendar('&with='.$this->anna->getId());
        self::assertSame([], $c['others'], 'Not taken');
        self::assertSame([['id' => $this->anna->getId(), 'place' => 'home', 'start' => 480, 'minutes' => 240]], $c['presence']['2027-01-12']['people']);
        self::assertSame([], $this->ok('GET', '/api/availability?day=2027-01-12&start=540&minutes=30&skip=0'));
        $this->client->loginUser($this->anna);
        $this->whole(true);
        $this->client->loginUser($this->ben);
        self::assertSame([['id' => $this->anna->getId(), 'place' => 'away']], $this->calendar()['presence']['2027-01-12']['people']);
    }

    public function testSeveralDaysAndOnlyWorkdays(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 2, 5], 'homeofficeDays' => [2]]);
        // Wednesday is already marked as working from home all day; Tuesday, Thursday and Friday are not workdays
        $this->home(480, 120, ['day' => '2027-01-11', 'to' => '2027-01-17']);
        self::assertSame(['2027-01-11', '2027-01-16'], array_column($this->calendar()['absences'], 'day'));
        $this->refused(422, 'POST', '/api/absences', ['day' => '2027-01-13', 'start' => 480, 'minutes' => 60, 'kind' => 'home'], 'ganz im Homeoffice');
        $this->refused(422, 'POST', '/api/absences', ['day' => '2027-01-14', 'start' => 480, 'minutes' => 60], 'kein Arbeitstag');
        $this->refused(422, 'POST', '/api/absences', ['day' => '2027-01-14', 'to' => '2027-01-15', 'start' => 480, 'minutes' => 60], 'kein Arbeitstag');
        $id = $this->put(840, 60, '2027-01-13');
        $this->refused(422, 'PATCH', "/api/absences/$id", ['day' => '2027-01-15', 'start' => 840, 'minutes' => 60], 'kein Arbeitstag');
        $s = $this->ok('GET', '/api/settings/calendar');
        self::assertSame(['2027-01-11' => [['kind' => 'home', 'start' => 480, 'minutes' => 120]], '2027-01-13' => [['kind' => 'away', 'start' => 840, 'minutes' => 60]], '2027-01-16' => [['kind' => 'home', 'start' => 480, 'minutes' => 120]]], $s['parts']);
        self::assertSame(['home' => 0, 'away' => 0], $s['year']);
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0]]);
        $this->ok('PATCH', "/api/absences/$id", ['day' => '2027-01-13', 'start' => 900, 'minutes' => 60]);
        $this->ok('DELETE', "/api/absences/$id");
    }

    public function testFreeDaysInsideAnAbsenceAreNotBookable(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 2, 4]]);
        $l = new BookingLink($this->em()->find(Member::class, $this->anna->getId()));
        $l->setTitle('Gespräch');
        $l->setDuration(60);
        $l->setLead(0);
        $l->setWeekdays([0, 1, 2, 3, 4]);
        $this->em()->persist($l);
        $this->em()->flush();
        $days = fn () => array_slice(array_keys(static::getContainer()->get(Booking::class)->slots($l)), 0, 4);
        self::assertSame(['2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14'], $days());
        $this->ok('POST', '/api/presence', ['kind' => 'away', 'from' => '2027-01-11', 'to' => '2027-01-13', 'set' => true]);
        self::assertSame(['2027-01-14', '2027-01-15', '2027-01-18', '2027-01-19'], $days(), 'The free Tuesday in between counts too');
    }

    public function testBadInput(): void
    {
        foreach ([['start' => 600, 'minutes' => 10], ['start' => 1400, 'minutes' => 60], ['start' => -15, 'minutes' => 60], ['start' => '600', 'minutes' => 60], ['start' => 600], ['day' => 'morgen', 'start' => 600, 'minutes' => 60], ['day' => '2025-06-02', 'start' => 600, 'minutes' => 60], ['day' => '2035-06-04', 'start' => 600, 'minutes' => 60]] as $b) {
            $this->refused(422, 'POST', '/api/absences', $b + ['day' => '2027-01-12']);
        }
        self::assertSame([], $this->mine());
    }
}
