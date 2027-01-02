<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Event;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Tasks\Clock;

final class CalendarTest extends WorkspaceTestCase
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

    /** @param array<string, mixed> $x */
    private function add(string $title, string $day, int $start, array $x = []): int
    {
        return $this->ok('POST', '/api/events', $x + ['title' => $title, 'day' => $day, 'start' => $start, 'minutes' => 60])['id'];
    }

    /** @return list<array<string, mixed>> */
    private function events(string $from = '2027-01-11', string $to = '2027-02-15'): array
    {
        return $this->ok('GET', "/api/calendar?from=$from&to=$to")['events'];
    }

    /** @return list<string> "day start title" */
    private function plan(string $from = '2027-01-11', string $to = '2027-02-15'): array
    {
        $l = array_map(static fn ($e) => substr($e['day'], 5).' '.sprintf('%02d:%02d', intdiv($e['start'], 60), $e['start'] % 60).' '.$e['title'].($e['cancelled'] ? ' ✗' : ''), $this->events($from, $to));
        sort($l);

        return $l;
    }

    public function testRangeForThePhoneList(): void
    {
        $this->ok('GET', '/api/calendar?from=2026-12-07&to=2028-01-03');
        $this->refused(422, 'GET', '/api/calendar?from=2026-12-07&to=2028-02-07');
        $this->refused(422, 'GET', '/api/calendar?from=2026-12-07&to=2026-12-07');
    }

    public function testTitleAndTimeAreRequired(): void
    {
        $ok = ['title' => 'A', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60];
        $this->refused(422, 'POST', '/api/events', ['title' => ' '] + $ok, 'Titel');
        foreach ([['day' => '2027-02-30'], ['start' => -15], ['minutes' => 0], ['start' => 1400, 'minutes' => 60]] as $bad) {
            $this->refused(422, 'POST', '/api/events', $bad + $ok);
        }
        $this->refused(422, 'POST', '/api/events', ['blocker' => 20] + $ok, 'Blocker');
        $this->refused(422, 'POST', '/api/events', ['repeat' => 'weekly', 'until' => '2027-01-01'] + $ok, 'endet vor');
        self::assertSame([], $this->events());
        $this->add('Spät', '2027-01-12', 1380);
        self::assertSame([1380, 60], [$this->events()[0]['start'], $this->events()[0]['minutes']]);
    }

    public function testChangeKeepsWhatIsNotSent(): void
    {
        $id = $this->add('Kunde', '2027-01-12', 600, ['location' => 'Büro', 'blocker' => 30, 'reminder' => null, 'private' => true, 'note' => 'Muster']);
        $this->ok('PATCH', "/api/events/$id", ['day' => '2027-01-13', 'start' => 660]);
        $e = $this->events()[0];
        self::assertSame(['2027-01-13', 660, 60, 'Büro', 30, null, true, 'Muster'], [$e['day'], $e['start'], $e['minutes'], $e['location'], $e['blocker'], $e['reminder'], $e['private'], $e['note']]);
        $this->ok('PATCH', "/api/events/$id", ['day' => '2027-01-13', 'start' => 630, 'minutes' => 90]);
        $e = $this->events()[0];
        self::assertSame([630, 90, 'Büro', 30], [$e['start'], $e['minutes'], $e['location'], $e['blocker']]);
        $this->ok('PATCH', "/api/events/$id", ['start' => 660, 'minutes' => 60]);
        $this->refused(422, 'PATCH', "/api/events/$id", ['title' => '', 'start' => 700]);
        self::assertSame(660, $this->events()[0]['start']);
    }

    public function testSeriesOnlyThisOrAllFollowing(): void
    {
        $id = $this->add('Runde', '2027-01-11', 540, ['repeat' => 'weekly']);
        $this->refused(422, 'PATCH', "/api/events/$id", ['title' => 'X'], 'alle folgenden');
        $this->refused(422, 'PATCH', "/api/events/$id", ['title' => 'X', 'scope' => 'one', 'occ' => '2027-01-12'], 'nicht mehr');
        $this->refused(422, 'DELETE', "/api/events/$id", null, 'alle folgenden');
        $this->refused(422, 'PATCH', "/api/events/$id", ['title' => ' ', 'scope' => 'one', 'occ' => '2027-01-18']);
        self::assertSame(['01-11 09:00 Runde', '01-18 09:00 Runde', '01-25 09:00 Runde', '02-01 09:00 Runde', '02-08 09:00 Runde'], $this->plan());

        $this->ok('PATCH', "/api/events/$id", ['scope' => 'one', 'occ' => '2027-01-18', 'day' => '2027-01-19', 'start' => 600, 'repeat' => 'daily']);
        $this->ok('PATCH', "/api/events/$id", ['scope' => 'one', 'occ' => '2027-01-25', 'title' => 'Kurz']);
        self::assertSame(['01-11 09:00 Runde', '01-19 10:00 Runde', '01-25 09:00 Kurz', '02-01 09:00 Runde', '02-08 09:00 Runde'], $this->plan());

        $next = $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-02-01', 'day' => '2027-02-02', 'title' => 'Neu'])['id'];
        self::assertSame(['01-11 09:00 Runde', '01-19 10:00 Runde', '01-25 09:00 Kurz', '02-02 09:00 Neu', '02-09 09:00 Neu'], $this->plan());

        $this->ok('DELETE', "/api/events/$next?scope=one&occ=2027-02-02");
        self::assertSame(['02-09 09:00 Neu'], $this->plan('2027-02-01'));
        $this->ok('DELETE', "/api/events/$next?scope=following&occ=2027-02-09");
        self::assertSame([], $this->plan('2027-02-01', '2027-06-01'));
    }

    public function testChangingTheWholeSeriesMovesSkippedDays(): void
    {
        $id = $this->add('Runde', '2027-01-11', 540, ['repeat' => 'weekly', 'until' => '2027-02-08']);
        $this->ok('DELETE', "/api/events/$id?scope=one&occ=2027-01-18");
        self::assertSame($id, $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-01-11', 'day' => '2027-01-12'])['id']);
        self::assertSame(['01-12 09:00 Runde', '01-26 09:00 Runde', '02-02 09:00 Runde', '02-09 09:00 Runde'], $this->plan());
    }

    public function testEndMovesWithTheSeries(): void
    {
        $id = $this->add('Runde', '2027-01-11', 540, ['repeat' => 'weekly', 'until' => '2027-01-25']);
        // The last one to Tuesday: it stays although it lies after the old end
        $last = $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-01-25', 'day' => '2027-01-26'])['id'];
        self::assertSame(['01-11 09:00 Runde', '01-18 09:00 Runde', '01-26 09:00 Runde'], $this->plan());
        $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-01-11', 'day' => '2027-01-13']);
        self::assertSame(['01-13 09:00 Runde', '01-20 09:00 Runde', '01-26 09:00 Runde'], $this->plan());
        $this->ok('DELETE', "/api/events/$id?scope=one&occ=2027-01-13");
        $this->ok('DELETE', "/api/events/$id?scope=following&occ=2027-01-20");
        $this->ok('DELETE', "/api/events/$last?scope=following&occ=2027-01-26");
        self::assertSame([], $this->em()->getRepository(Event::class)->findAll());
    }

    public function testMonthEndSurvivesSplitting(): void
    {
        $id = $this->add('Miete', '2027-01-31', 540, ['repeat' => 'monthly', 'private' => true]);
        $this->ok('DELETE', "/api/events/$id?scope=one&occ=2027-04-30");
        $id = $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-02-28', 'title' => 'Pacht'])['id'];
        self::assertSame(['01-31 09:00 Miete', '02-28 09:00 Pacht', '03-31 09:00 Pacht', '05-31 09:00 Pacht'], $this->plan('2027-01-01', '2027-06-01'));
        $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-02-28', 'day' => '2027-02-15']);
        self::assertSame(['01-31 09:00 Miete', '02-15 09:00 Pacht', '03-15 09:00 Pacht', '05-15 09:00 Pacht'], $this->plan('2027-01-01', '2027-06-01'));
    }

    public function testStrangeInputIsRefused(): void
    {
        $ok = ['title' => 'A', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60];
        foreach (["2027-01-12\0", ['x'], 5, '2027-1-2'] as $day) {
            $this->refused(422, 'POST', '/api/events', ['day' => $day] + $ok);
            $this->refused(422, 'POST', '/api/presence', ['from' => $day, 'kind' => 'home']);
        }
        $this->refused(422, 'POST', '/api/events', ['title' => ['x']] + $ok);
        $this->refused(422, 'POST', '/api/booking-links', ['title' => ['x'], 'kinds' => [['y']]]);
        self::assertSame([], $this->events());
    }

    public function testColleaguesAreInRightAway(): void
    {
        $id = $this->add('Teamfoto', '2027-01-12', 840, ['with' => [$this->ben->getId(), $this->anna->getId(), 999], 'private' => true, 'note' => 'Hemd', 'blocker' => 60]);
        self::assertSame([['id' => $this->ben->getId(), 'out' => false]], $this->events()[0]['with']);

        $this->client->loginUser($this->ben);
        $e = $this->events()[0];
        self::assertSame(['Teamfoto', 'Hemd', false, ['kind' => 'invited', 'what' => ['invited']], 0], [$e['title'], $e['note'], $e['host'], $e['news'], $e['blocker']]);
        $this->refused(404, 'PATCH', "/api/events/$id", ['title' => 'Anders']);
        $this->refused(404, 'DELETE', "/api/events/$id");
        $this->ok('POST', "/api/events/$id/seen");
        self::assertNull($this->events()[0]['news']);

        $this->client->loginUser($this->anna);
        $this->ok('PATCH', "/api/events/$id", ['start' => 900]);
        $this->ok('PATCH', "/api/events/$id", ['location' => 'Studio']);
        self::assertNull($this->events()[0]['news']);
        $this->client->loginUser($this->ben);
        self::assertSame(['kind' => 'changed', 'what' => ['time', 'place']], $this->events()[0]['news']);

        $this->ok('POST', "/api/events/$id/seen");
        $this->client->loginUser($this->anna);
        $this->ok('PATCH', "/api/events/$id", ['note' => 'Jacke']);
        $this->client->loginUser($this->ben);
        self::assertNull($this->events()[0]['news']);
    }

    public function testDecliningTellsTheHost(): void
    {
        $id = $this->add('Runde', '2027-01-11', 540, ['repeat' => 'weekly', 'with' => [$this->ben->getId()]]);
        $this->client->loginUser($this->ben);
        $this->ok('POST', "/api/events/$id/decline", ['scope' => 'one', 'occ' => '2027-01-18']);
        self::assertSame(['01-11 09:00 Runde', '01-25 09:00 Runde', '02-01 09:00 Runde', '02-08 09:00 Runde'], $this->plan());
        $this->ok('POST', "/api/events/$id/decline", ['scope' => 'one', 'occ' => '2027-01-18', 'back' => true]);
        self::assertContains('01-18 09:00 Runde', $this->plan());
        $this->ok('POST', "/api/events/$id/decline", ['scope' => 'following', 'occ' => '2027-01-25']);
        self::assertSame(['01-11 09:00 Runde', '01-18 09:00 Runde'], $this->plan());

        $this->client->loginUser($this->anna);
        $e = $this->events()[2];
        self::assertEquals([['kind' => 'declined', 'who' => 'Ben', 'day' => '2027-01-25', 'series' => 'following'], true], [$e['news'], $e['with'][0]['out']]);
        self::assertFalse($this->events()[0]['with'][0]['out']);
        $this->ok('POST', "/api/events/$id/seen");
        self::assertNull($this->events()[0]['news']);

        // New time: the earlier decline no longer applies
        $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-01-25', 'start' => 600]);
        $this->client->loginUser($this->ben);
        self::assertContains('01-25 10:00 Runde', $this->plan());
    }

    public function testCancelledStaysUntilDismissed(): void
    {
        $id = $this->add('Teamfoto', '2027-01-12', 840, ['with' => [$this->ben->getId()]]);
        $this->ok('DELETE', "/api/events/$id");
        self::assertSame([], $this->events());
        $this->refused(404, 'PATCH', "/api/events/$id", ['title' => 'Zurück']);
        $this->client->loginUser($this->ben);
        self::assertSame(['01-12 14:00 Teamfoto ✗'], $this->plan());
        $this->ok('POST', "/api/events/$id/dismiss");
        self::assertSame([], $this->events());

        $this->client->loginUser($this->anna);
        $id = $this->add('Runde', '2027-01-11', 540, ['repeat' => 'weekly', 'with' => [$this->ben->getId()]]);
        $this->ok('DELETE', "/api/events/$id?scope=one&occ=2027-01-18");
        self::assertNotContains('01-18 09:00 Runde', $this->plan());
        $this->client->loginUser($this->ben);
        self::assertSame(['01-11 09:00 Runde', '01-18 09:00 Runde ✗', '01-25 09:00 Runde'], $this->plan('2027-01-11', '2027-02-01'));
        Clock::set('2027-01-19 09:00');
        self::assertSame(['01-11 09:00 Runde', '01-25 09:00 Runde'], $this->plan('2027-01-11', '2027-02-01'));
    }

    public function testOnlyHostAndInvitedMayTouchAnEvent(): void
    {
        $id = $this->add('Vertraulich', '2027-01-12', 840);
        $this->client->loginUser($this->ben);
        foreach ([['PATCH', '', ['title' => 'X']], ['DELETE', '', null], ['POST', '/seen', []], ['POST', '/dismiss', []], ['POST', '/decline', []]] as [$m, $path, $b]) {
            $this->refused(404, $m, "/api/events/$id$path", $b);
        }
        $this->client->restart();
        foreach ([['GET', '/api/calendar'], ['GET', '/api/search/events?q=ver'], ['GET', '/api/availability?day=2027-01-12&start=0&minutes=60'], ['POST', '/api/events'], ['PATCH', "/api/events/$id"], ['DELETE', "/api/events/$id"], ['POST', "/api/events/$id/decline"], ['POST', '/api/presence'], ['GET', '/api/settings/calendar']] as [$m, $url]) {
            $this->refused(302, $m, $url, 'GET' === $m ? null : []);
        }
        $this->client->loginUser($this->anna);
        self::assertSame(['01-12 14:00 Vertraulich'], $this->plan());
    }

    public function testMailOriginOnlyWithAccess(): void
    {
        $em = $this->em();
        $acc = new MailAccount($em->find(Member::class, $this->anna->getId()), MailAccount::PROTECTED, 'Büro', 'anna@kern-design.example', 'Anna Kern');
        $acc->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', 'anna');
        $em->persist($acc);
        $em->flush();
        $from = ['fromMail' => ['account' => $acc->getId(), 'message' => 'abc@example.de']];
        $this->add('Aus Mail', '2027-01-12', 600, $from + ['with' => [$this->ben->getId()]]);
        self::assertSame(['account' => $acc->getId(), 'message' => 'abc@example.de'], $this->events()[0]['origin']);
        $this->client->loginUser($this->ben);
        self::assertStringNotContainsString('abc@example.de', (string) json_encode($this->events()));
        $this->refused(422, 'POST', '/api/events', $from + ['title' => 'X', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60]);
    }

    public function testAvailabilitySaysOnlyBusyOrAway(): void
    {
        $clara = $this->member('clara');
        $this->client->loginUser($this->ben);
        $id = $this->add('Arzt', '2027-01-12', 600, ['private' => true, 'blocker' => 30]);
        $this->client->loginUser($clara);
        $this->ok('POST', '/api/presence', ['from' => '2027-01-12', 'kind' => 'away']);
        $this->client->loginUser($this->anna);
        $ask = fn (int $start, int $skip = 0) => $this->ok('GET', "/api/availability?day=2027-01-12&start=$start&minutes=30&skip=$skip");
        $away = ['id' => $clara->getId(), 'why' => 'away'];
        self::assertSame([['id' => $this->ben->getId(), 'why' => 'busy'], $away], $ask(615));
        self::assertSame([['id' => $this->ben->getId(), 'why' => 'busy'], $away], $ask(660), 'The buffer afterwards counts too');
        self::assertSame([$away], $ask(690));
        self::assertSame([$away], $ask(615, $id));
        $this->refused(422, 'GET', '/api/availability?day=2027-01-12&start=1430&minutes=30');
    }

    public function testRemindersIgnoreTheBlocker(): void
    {
        Clock::set(null);
        $at = new \DateTimeImmutable('+2 hours');
        if ($at->format('Y-m-d') !== date('Y-m-d') || (int) $at->format('G') > 22) {
            $at = new \DateTimeImmutable('tomorrow 00:30');
        }
        $this->add('Bald', $at->format('Y-m-d'), (int) $at->format('G') * 60 + (int) $at->format('i'), ['blocker' => 60, 'reminder' => 15]);
        $r = $this->ok('GET', '/api/reminders');
        self::assertSame([['Bald', 15, $at->modify('-15 minutes')->format('Y-m-d\TH:i')]], array_map(static fn ($x) => [$x['title'], $x['minutes'], $x['at']], $r));
        self::assertCount(1, $this->em()->getRepository(Event::class)->findAll());
    }
}
