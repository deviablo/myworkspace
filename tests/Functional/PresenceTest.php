<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Tasks\Clock;

final class PresenceTest extends WorkspaceTestCase
{
    private Member $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($this->anna);
    }

    /** @return array<string, string> day => home or away */
    private function mine(string $from = '2027-01-11', string $to = '2027-02-01'): array
    {
        return array_filter(array_map(static fn ($p) => $p['me'], $this->ok('GET', "/api/calendar?from=$from&to=$to")['presence']));
    }

    /** @return array<string, mixed> */
    private function mark(string $kind, string $from, ?string $to = null, bool $set = true): array
    {
        return $this->ok('POST', '/api/presence', ['kind' => $kind, 'from' => $from, 'to' => $to ?? $from, 'set' => $set]);
    }

    public function testRangeSkipsWeekendsAndHolidays(): void
    {
        $this->mark('away', '2027-03-25', '2027-03-30');
        // Good Friday, weekend, Easter Monday
        self::assertSame(['2027-03-25' => 'away', '2027-03-30' => 'away'], $this->mine('2027-03-22', '2027-04-05'));
        self::assertSame([], $this->ok('GET', '/api/calendar?from=2027-03-26&to=2027-03-27')['presence']['2027-03-26']['can']);
    }

    public function testHomeAndAwayExcludeEachOtherAndFixedDaysComeBack(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['homeofficeDays' => [2]]);
        self::assertSame(['2027-01-13' => 'home', '2027-01-20' => 'home'], $this->mine('2027-01-11', '2027-01-25'));
        $this->mark('home', '2027-01-13', null, false);
        $this->mark('home', '2027-01-14');
        self::assertSame(['2027-01-14' => 'home', '2027-01-20' => 'home'], $this->mine('2027-01-11', '2027-01-25'));
        $this->mark('away', '2027-01-19', '2027-01-21');
        self::assertSame('away', $this->mine()['2027-01-20']);
        $this->mark('away', '2027-01-19', '2027-01-21', false);
        self::assertSame(['2027-01-14' => 'home', '2027-01-20' => 'home'], $this->mine('2027-01-11', '2027-01-25'));
        $this->mark('away', '2027-01-20', null, false);
        self::assertSame('home', $this->mine()['2027-01-20']);
    }

    public function testPastStaysWhenFixedDaysChange(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['homeofficeDays' => [1]]);
        $this->mark('away', '2027-01-07');
        Clock::set('2027-01-20 09:00');
        $this->ok('PUT', '/api/settings/calendar', ['homeofficeDays' => [3]]);
        self::assertSame(['2027-01-07' => 'away', '2027-01-12' => 'home', '2027-01-19' => 'home', '2027-01-21' => 'home', '2027-01-28' => 'home'], $this->mine('2027-01-04'));
        $this->mark('home', '2026-12-02');
        $this->refused(422, 'POST', '/api/presence', ['kind' => 'home', 'from' => '2026-11-30']);
        // Counted up to today and only this year: 12 and 19 January at home, 7 January away
        $this->mark('away', '2027-02-01', '2027-02-05');
        $s = $this->ok('GET', '/api/settings/calendar');
        self::assertSame(['home' => 2, 'away' => 1], $s['year']);
        self::assertSame(['new_year', 'good_friday'], [$s['holidays']['2027-01-01'], $s['holidays']['2027-03-26']]);
    }

    public function testOnlyOwnWorkdays(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 2, 5]]);
        $can = array_map(static fn ($p) => $p['can'], $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18')['presence']);
        self::assertSame(['2027-01-11', '2027-01-13', '2027-01-16'], array_keys(array_filter($can)));
        foreach (['away', 'home'] as $kind) {
            $this->mark($kind, '2027-01-11', '2027-01-17');
            self::assertSame(['2027-01-11' => $kind, '2027-01-13' => $kind, '2027-01-16' => $kind], $this->mine('2027-01-11', '2027-01-18'));
        }
        self::assertSame([2, 5], $this->ok('PUT', '/api/settings/calendar', ['homeofficeDays' => [1, 2, 5]])['homeofficeDays']);
        $this->mark('away', '2027-01-11', '2027-01-17');
        Clock::set('2027-01-18 09:00');
        self::assertSame(3, $this->ok('GET', '/api/settings/calendar')['year']['away']);
    }

    public function testHintCountsTasksLeftInTheTime(): void
    {
        $t = $this->ok('POST', '/api/tasks', ['title' => 'Angebot', 'minutes' => 60])['id'];
        $this->ok('PUT', "/api/tasks/$t/slot", ['day' => '2027-01-13', 'start' => 600]);
        $r = $this->ok('POST', '/api/tasks', ['title' => 'Post', 'minutes' => 15, 'repeat' => 'daily'])['id'];
        $this->ok('PUT', "/api/tasks/$r/slot", ['day' => '2027-01-12', 'start' => 540]);
        self::assertSame(1, $this->mark('away', '2027-01-13', '2027-01-14')['tasks']);
        self::assertSame(0, $this->mark('away', '2027-01-13', '2027-01-14')['tasks']);
        self::assertSame(0, $this->mark('home', '2027-01-13')['tasks']);
        self::assertContains('Angebot', array_column($this->ok('GET', '/api/calendar?from=2027-01-13&to=2027-01-14')['slots'], 'title'));
    }

    public function testOthersSeeHouseOrMoonAndNothingElse(): void
    {
        $this->mark('away', '2027-01-12');
        $this->mark('home', '2027-01-13');
        $this->client->loginUser($this->member('ben'));
        $p = $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18')['presence'];
        self::assertSame([['id' => $this->anna->getId(), 'place' => 'away']], $p['2027-01-12']['people']);
        self::assertSame([['id' => $this->anna->getId(), 'place' => 'home']], $p['2027-01-13']['people']);
        self::assertSame([], $p['2027-01-14']['people']);
        $this->mark('away', '2027-01-14');
        self::assertSame([], array_values(array_filter($this->ok('GET', '/api/calendar?from=2027-01-14&to=2027-01-15')['presence']['2027-01-14']['people'])));
    }

    public function testInvalidRequests(): void
    {
        foreach ([['kind' => 'office', 'from' => '2027-01-12'], ['kind' => 'home'], ['kind' => 'home', 'from' => '2027-01-13', 'to' => '2027-01-12'], ['kind' => 'away', 'from' => '2027-01-12', 'to' => '2029-01-12']] as $b) {
            $this->refused(422, 'POST', '/api/presence', $b);
        }
        self::assertNotNull($this->em()->find(WorkspaceSettings::class, 1));
    }

    public function testHoursPerWeekday(): void
    {
        $usual = array_fill(0, 7, [540, 1020]);
        self::assertSame($usual, $this->ok('GET', '/api/settings/calendar')['hours']);
        $hours = $this->ok('PUT', '/api/settings/calendar', ['hours' => [0 => [480, 1000 - 10], 4 => [300, 360]]])['hours'];
        self::assertSame([[480, 990], [540, 1020], [540, 1020], [540, 1020], [300, 360], [540, 1020], [540, 1020]], $hours);
        foreach ([[299, 600], [540, 1335], [540, 585], [600, 540], [541, 700], ['x', 700], 'x', [540]] as $bad) {
            $this->refused(422, 'PUT', '/api/settings/calendar', ['hours' => [1 => $bad, 0 => [600, 720]]]);
        }
        $this->refused(422, 'PUT', '/api/settings/calendar', ['hours' => [7 => [540, 1020]]]);
        self::assertSame($hours, $this->ok('GET', '/api/settings/calendar')['hours']);
        $this->ok('PUT', '/api/settings/calendar', ['workdays' => [1, 2, 3, 4]]);
        self::assertSame([480, 990], $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 1, 2, 3, 4]])['hours'][0]);
        self::assertSame([2, 5, 6], $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 2, 5, 6], 'homeofficeDays' => [1, 2, 5, 6]])['homeofficeDays']);
    }

    public function testPastHomeofficeStays(): void
    {
        $this->ok('PUT', '/api/settings/calendar', ['homeofficeDays' => [2]]);
        Clock::set('2027-01-21 09:00');
        $this->ok('GET', '/api/settings/calendar');
        $r = $this->ok('PUT', '/api/settings/calendar', ['workdays' => [0, 1, 3, 4], 'homeofficeDays' => []]);
        self::assertSame('home', $r['days']['2027-01-13'] ?? null);
        self::assertArrayNotHasKey('2027-01-27', $r['days']);
    }
}
