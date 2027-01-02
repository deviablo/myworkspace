<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\Subscriptions;
use App\Entity\Member;
use App\Entity\Subscription;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SubscriptionTest extends WorkspaceTestCase
{
    private const ICS = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-WR-CALNAME:Schulferien NRW\r\n"
        ."BEGIN:VEVENT\r\nUID:a@x\r\nDTSTART;VALUE=DATE:20261221\r\nDTEND;VALUE=DATE:20270107\r\nSUMMARY:Weihnachtsferien\r\nEND:VEVENT\r\n"
        ."BEGIN:VEVENT\r\nUID:b@x\r\nDTSTART;TZID=Europe/Berlin:20261201T180000\r\nDTEND;TZID=Europe/Berlin:20261201T190000\r\nRRULE:FREQ=WEEKLY;COUNT=3\r\nSUMMARY:Elternabend\r\nLOCATION:Aula\r\nEND:VEVENT\r\n"
        ."END:VCALENDAR\r\n";

    public function testParseExpandsSeriesAndAllDay(): void
    {
        $p = static::getContainer()->get(Subscriptions::class)->parse(self::ICS);
        self::assertSame('Schulferien NRW', $p['name']);
        $ferien = array_values(array_filter($p['events'], static fn ($e) => 'Weihnachtsferien' === $e['title']))[0];
        self::assertTrue($ferien['allDay']);
        self::assertSame(['2026-12-21', '2027-01-06'], [$ferien['start']->format('Y-m-d'), $ferien['end']->format('Y-m-d')]);
        $abende = array_values(array_filter($p['events'], static fn ($e) => 'Elternabend' === $e['title']));
        self::assertCount(3, $abende);
        self::assertSame('2026-12-15 18:00', $abende[2]['start']->format('Y-m-d H:i'));
        self::assertSame('Aula', $abende[0]['location']);
    }

    public function testInternalAddressesAreBlocked(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        foreach (['http://127.0.0.1/kalender.ics', 'webcal://192.168.1.10/x.ics', 'file:///etc/passwd'] as $url) {
            $r = $this->api('POST', '/api/subscriptions', ['url' => $url, 'name' => 'X']);
            self::assertSame(422, $this->httpStatus(), $url);
            self::assertNotEmpty($r['error']);
        }
    }

    private function mock(int $times): void
    {
        $this->client->disableReboot();
        static::getContainer()->set('http_client', new MockHttpClient(array_fill(0, $times, new MockResponse(self::ICS, ['response_headers' => ['ETag' => '"v1"']]))));
    }

    public function testSubscribeShowsEventsOnlyForOwner(): void
    {
        $this->mock(1);
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $s = $this->ok('POST', '/api/subscriptions', ['url' => 'webcal://93.184.216.34/ferien.ics']);
        self::assertSame(['Schulferien NRW', 'https://93.184.216.34/ferien.ics', false, true], [$s['name'], $s['url'], $s['blocking'], $s['shown']]);
        $range = '/api/calendar?from=2026-11-30&to=2027-01-10';
        $cal = $this->ok('GET', $range);
        self::assertSame(['Elternabend', 'Elternabend', 'Elternabend'], array_column($cal['feed'], 'title'));
        self::assertSame([1080, 60, 'Aula'], [$cal['feed'][0]['start'], $cal['feed'][0]['minutes'], $cal['feed'][0]['location']]);
        self::assertCount(17, $cal['feedDays'], 'Without a time: a circle on every day');
        self::assertSame('Weihnachtsferien', $cal['feedDays']['2027-01-06'][0]['title']);
        self::assertSame('Schulferien NRW', $cal['subscriptions'][0]['name']);

        $this->ok('PATCH', '/api/subscriptions/'.$s['id'], ['shown' => false, 'blocking' => true, 'name' => 'Ferien']);
        $cal = $this->ok('GET', $range);
        self::assertSame([[], [], 'Ferien', true], [$cal['feed'], $cal['feedDays'], $cal['subscriptions'][0]['name'], $cal['subscriptions'][0]['blocking']]);

        $this->client->loginUser($this->member('ben'));
        $cal = $this->ok('GET', $range);
        self::assertSame([[], [], []], [$cal['feed'], $cal['feedDays'], $cal['subscriptions']]);
        $this->refused(404, 'PATCH', '/api/subscriptions/'.$s['id'], ['name' => 'X']);
        $this->refused(404, 'DELETE', '/api/subscriptions/'.$s['id']);
        $this->client->restart();
        foreach ([['POST', ''], ['PATCH', '/'.$s['id']], ['DELETE', '/'.$s['id']], ['POST', '/refresh']] as [$m, $path]) {
            $this->refused(302, $m, '/api/subscriptions'.$path, []);
        }
    }

    public function testAtMostThreeAlsoWhenHidden(): void
    {
        $this->mock(4);
        $this->client->loginUser($this->member('anna'));
        $colors = [];
        for ($i = 0; $i < 3; ++$i) {
            $s = $this->ok('POST', '/api/subscriptions', ['url' => 'https://93.184.216.34/'.$i.'.ics', 'name' => 'Abo '.$i]);
            $colors[] = $s['color'];
        }
        self::assertCount(3, array_unique($colors));
        $this->ok('PATCH', '/api/subscriptions/'.$s['id'], ['shown' => false]);
        $this->refused(409, 'POST', '/api/subscriptions', ['url' => 'https://93.184.216.34/4.ics'], 'Höchstens drei');
        $this->ok('DELETE', '/api/subscriptions/'.$s['id']);
        $this->ok('POST', '/api/subscriptions', ['url' => 'https://93.184.216.34/4.ics']);
    }

    private static function cal(string $events): string { return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n".$events."END:VCALENDAR\r\n"; }

    private static function ev(int $n, string $lines): string { return "BEGIN:VEVENT\r\nUID:$n@x\r\n$lines\r\nSUMMARY:E$n\r\nEND:VEVENT\r\n"; }

    public function testHostileCalendarsStayWithinLimits(): void
    {
        $subs = static::getContainer()->get(Subscriptions::class);
        $start = microtime(true);
        $day = (new \DateTimeImmutable('-300 days'))->format('Ymd');
        $many = '';
        for ($i = 0; $i < 50; ++$i) {
            $many .= self::ev($i, "DTSTART:{$day}T100000Z\r\nRRULE:FREQ=DAILY");
        }
        $peak = memory_get_usage();
        memory_reset_peak_usage();
        self::assertCount(Subscriptions::MAX_EVENTS, $subs->parse(self::cal($many))['events']);
        self::assertLessThan(60_000_000, memory_get_peak_usage() - $peak);

        $r = $subs->parse(self::cal(
            self::ev(1, "DTSTART:{$day}T100000Z\r\nDURATION:P9999999D")
            .self::ev(2, "DTSTART:{$day}T100000Z\r\nRRULE:FREQ=DAILY;BYHOUR=25")
            .self::ev(3, "DTSTART:{$day}T100000Z\r\nRRULE:FREQ=SECONDLY")
            .self::ev(4, "DTSTART:{$day}T100000Z\r\nRRULE:FREQ=YEARLY;INTERVAL=999999999")
            .self::ev(5, "DTSTART:Quatsch")
            .self::ev(6, "DTSTART:{$day}T100000Z\r\nRRULE:FREQ=WEEKLY;COUNT=2")
            .self::ev(7, "DTSTART:20000101T100000Z\r\nRRULE:FREQ=DAILY;UNTIL={$day}T110000Z").self::ev(8, "DTSTART:{$day}T100000Z\r\nLOCATION:\xfc")));
        self::assertSame(['E2' => 1, 'E3' => 1, 'E4' => 1, 'E6' => 2, 'E8' => 1], array_diff_key(array_count_values(array_column($r['events'], 'title')), ['E7' => 1]));
        foreach ([str_repeat(self::ev(1, "DTSTART:{$day}T100000Z"), 2001), 'DTSTART'.str_repeat(';a=b', 300000).":x\r\n"] as $big) {
            try {
                $subs->parse(self::cal($big));
                self::fail('Too big');
            } catch (\RuntimeException $e) {
                self::assertSame('subscription.too_big', $e->getMessage());
            }
        }
        self::assertLessThan(10, microtime(true) - $start);
    }

    /** An ordinary work calendar: many attendees, long descriptions, Outlook's own extensions */
    public function testBusyWorkCalendarIsFine(): void
    {
        $day = (new \DateTimeImmutable('-300 days'))->format('Ymd');
        $x = '';
        for ($i = 0; $i < 1200; ++$i) {
            $who = '';
            for ($k = 0; $k < 5; ++$k) {
                $who .= "ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=ACCEPTED;RSVP=TRUE;CN=Person $k:mailto:person$k\r\n @firma.example\r\n";
            }
            $x .= self::ev($i, "DTSTART:{$day}T100000Z\r\n{$who}X-ALT-DESC;FMTTYPE=text/html:<html>\r\n  a;b;c;d;e;f;g;h\r\n DTSTART:falsch\r\nDESCRIPTION:eins;zwei\r\n  drei\r\nBEGIN:VALARM\r\nTRIGGER:-PT15M\r\nDURATION:PT5M\r\nEND:VALARM\r\nDURATION:PT30M");
        }
        $subs = static::getContainer()->get(Subscriptions::class);
        $r = $subs->parse(self::cal($x));
        self::assertSame([1200, false], [\count($r['events']), $r['cut']]);
        self::assertSame(30, (int) $r['events'][0]['start']->diff($r['events'][0]['end'])->i);
    }

    public function testShortenedCalendarSaysSo(): void
    {
        $day = (new \DateTimeImmutable('-300 days'))->format('Ymd');
        $ics = self::cal(implode('', array_map(static fn (int $i) => self::ev($i, "DTSTART:{$day}T100000Z\r\nRRULE:FREQ=DAILY"), range(1, 8))));
        $this->client->disableReboot();
        static::getContainer()->set('http_client', new MockHttpClient([new MockResponse($ics), new MockResponse('', ['http_code' => 304]), new MockResponse(self::ICS)]));
        $anna = $this->member('anna');
        $this->client->loginUser($anna);
        $this->ok('POST', '/api/subscriptions', ['url' => 'https://93.184.216.34/viel.ics']);
        $say = fn () => $this->ok('GET', '/api/calendar?from=2026-11-30&to=2026-12-07')['subscriptions'][0]['error'];
        self::assertStringContainsString('sehr viele Termine', (string) $say());
        $refresh = fn () => static::getContainer()->get(Subscriptions::class)->refresh($this->em()->getRepository(Subscription::class)->findOneBy([]) ?? throw new \LogicException());
        $refresh();
        self::assertStringContainsString('sehr viele Termine', (string) $say(), 'Unchanged: the hint stays');
        $refresh();
        self::assertNull($say());
    }

    public function testFailingSubscriptionsBackOff(): void
    {
        $this->client->disableReboot();
        $asked = [];
        static::getContainer()->set('http_client', new MockHttpClient(function (string $m, string $url, array $o) use (&$asked) {
            $asked[] = [$url, $o['max_duration']];

            return str_contains($url, 'aus') ? throw new \Symfony\Component\HttpClient\Exception\TransportException('Failed to connect to 10.0.0.5 port 22') : new MockResponse(self::ICS);
        }));
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $em = $this->em();
        $em->persist($bad = new Subscription($anna, 'https://93.184.216.34/aus.ics', 'Aus', '#7a6ff0'));
        $em->persist($good = new Subscription($anna, 'https://93.184.216.34/gut.ics', 'Gut', '#7a6ff0'));
        $em->flush();
        $subs = static::getContainer()->get(Subscriptions::class);
        self::assertSame(2, $subs->refreshDue());
        self::assertSame([15.0, 15.0], array_map(floatval(...), array_column($asked, 1)));
        self::assertSame(['subscription.failed', null], [$bad->getError(), $good->getError()], 'Connection messages stay here');
        self::assertSame(0, $subs->refreshDue());
        $wait = [];
        for ($i = 0; $i < 8; ++$i) {
            $subs->refresh($bad);
            $wait[] = (int) round((($bad->getNextFetch()?->getTimestamp() ?? 0) - time()) / 60);
        }
        self::assertSame([60, 120, 240, 480, 960, 960, 960, 960], $wait);
        $this->client->loginUser($anna);
        $this->refused(422, 'POST', '/api/subscriptions', ['url' => 'https://93.184.216.34/aus.ics'], 'ließ sich nicht abrufen');
        $this->refused(422, 'POST', '/api/subscriptions', ['url' => 'https://93.184.216.34:22/x.ics'], 'Bitte gib einen Link');
    }
}
