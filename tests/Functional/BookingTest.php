<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\Booking;
use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\Member;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;
use App\Entity\Task;
use App\Entity\TaskSlot;
use App\Entity\Workplace;
use App\Tasks\Clock;

final class BookingTest extends WorkspaceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 08:00');
    }

    /** @param list<string> $kinds */
    private function link(Member $m, array $kinds = ['video'], int $lead = 0): BookingLink
    {
        $l = new BookingLink($m);
        $l->setTitle('Erstberatung');
        $l->setKinds($kinds);
        $l->setAddress('Hauptstraße 5, 50667 Köln');
        $l->setDuration(30);
        $l->setLead($lead);
        $this->em()->persist($l);
        $this->em()->flush();

        return $l;
    }

    /** @return array<string, list<string>> */
    private function slots(BookingLink $l): array { return static::getContainer()->get(Booking::class)->slots($l); }

    private function event(Member $m, string $title, string $from, string $to, int $blocker = 0): Event
    {
        $e = new Event($m, $title, new \DateTimeImmutable($from), new \DateTimeImmutable($to));
        $e->setBlocker($blocker);
        $this->em()->persist($e);
        $this->em()->flush();

        return $e;
    }

    public function testNextFourteenDaysWithinWorkingHours(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 12 * 60);
        $l = $this->link($anna, lead: 1);
        $slots = $this->slots($l);
        self::assertSame('2027-01-12', array_key_first($slots), 'From tomorrow');
        self::assertSame('2027-01-25', array_key_last($slots), '14 days');
        self::assertCount(10, $slots, 'Without weekends');
        self::assertSame(['09:00', '09:30', '10:00', '10:30', '11:00', '11:30'], $slots['2027-01-13']);

        $l->setHours([13 * 60, 14 * 60]);
        $l->setWeekdays([1, 3]);
        self::assertSame(['2027-01-12' => ['13:00', '13:30'], '2027-01-14' => ['13:00', '13:30'], '2027-01-19' => ['13:00', '13:30'], '2027-01-21' => ['13:00', '13:30']], $this->slots($l));
        $l->setHours(null);
        $l->setWeekdays(null);
        $anna->setWorkdays([0, 1, 5]);
        self::assertSame(['2027-01-12', '2027-01-18', '2027-01-19', '2027-01-25'], array_keys($this->slots($l)), 'Monday to Friday can be booked');

        $anna->setWorkdays([0, 1, 2, 3, 4]);
        $l->setLead(0);
        Clock::set('2027-01-11 10:10');
        self::assertSame(['10:30', '11:00', '11:30'], $this->slots($l)['2027-01-11']);
    }

    public function testLongerBlockerCounts(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 13 * 60);
        $l = $this->link($anna);
        $e = $this->event($anna, 'Kunde', '2027-01-12 10:30', '2027-01-12 11:00');
        self::assertSame(['09:00', '09:30', '10:00', '11:00', '11:30', '12:00', '12:30'], $this->slots($l)['2027-01-12']);
        $l->setBlocker(30);
        self::assertSame(['09:00', '09:30', '11:30', '12:00', '12:30'], $this->slots($l)['2027-01-12']);
        $e->setBlocker(30);
        $this->em()->flush();
        self::assertSame(['09:00', '09:30', '11:30', '12:00', '12:30'], $this->slots($l)['2027-01-12'], 'Not added up');
        $e->setBlocker(60);
        $this->em()->flush();
        self::assertSame(['09:00', '12:00', '12:30'], $this->slots($l)['2027-01-12']);
    }

    public function testWhatBlocks(): void
    {
        $anna = $this->member('anna');
        $ben = $this->member('ben');
        $anna->setWorkHours(9 * 60, 11 * 60);
        $l = $this->link($anna);
        $em = $this->em();
        $free = ['09:00', '09:30', '10:00', '10:30'];
        // An invitation blocks time, a declined one does not; the blocker belongs to Ben only
        $e = $this->event($ben, 'Runde', '2027-01-12 09:00', '2027-01-12 10:00', 60);
        $em->persist($a = new EventAttendee($e, $anna));
        $em->flush();
        self::assertSame(['10:00', '10:30'], $this->slots($l)['2027-01-12']);
        $a->decline(new \DateTimeImmutable('2027-01-12'), true);
        $em->flush();
        self::assertSame($free, $this->slots($l)['2027-01-12']);
        $t = Task::own($anna, 'Angebot', 60);
        $em->persist($t);
        $em->flush();
        self::assertSame($free, $this->slots($l)['2027-01-13']);
        $em->persist(new TaskSlot($t, new \DateTimeImmutable('2027-01-13'), 540, 90));
        $em->persist(new Workplace($anna, new \DateTimeImmutable('2027-01-14'), 'away'));
        $day = new \DateTimeImmutable('2027-01-15');
        $s = new Subscription($anna, 'https://example.org/x.ics', 'Kurse', '#7a6ff0');
        $em->persist($s);
        $em->persist(new SubscriptionEvent($s, 'Kurs', '', $day->setTime(9, 0), $day->setTime(10, 0), false));
        $em->persist(new SubscriptionEvent($s, 'Ferien', '', $day, $day, true));
        $em->flush();
        $slots = $this->slots($l);
        self::assertSame([['10:30'], null, $free], [$slots['2027-01-13'], $slots['2027-01-14'] ?? null, $slots['2027-01-15']]);
        $s->setBlocking(true);
        $em->flush();
        self::assertSame(['10:00', '10:30'], $this->slots($l)['2027-01-15']);
        $s->setShown(false);
        $em->flush();
        self::assertSame($free, $this->slots($l)['2027-01-15']);
        Clock::set('2027-03-24 08:00');
        self::assertSame(['2027-03-24', '2027-03-25', '2027-03-30', '2027-03-31', '2027-04-01', '2027-04-02', '2027-04-05', '2027-04-06', '2027-04-07'], array_keys($this->slots($l)), 'Easter');
    }

    public function testNoVisitsOnHomeofficeDays(): void
    {
        $anna = $this->member('anna');
        $anna->setHomeofficeDays([2]);
        $l = $this->link($anna, ['video', 'place']);
        $b = static::getContainer()->get(Booking::class);
        self::assertSame(['video'], $b->kinds($l, new \DateTimeImmutable('2027-01-13')));
        self::assertSame(['video', 'place'], $b->kinds($l, new \DateTimeImmutable('2027-01-14')));
        $html = (string) $this->client->request('GET', '/book/'.$l->getToken().'?day=2027-01-13&time=10:00')->html();
        self::assertStringNotContainsString('Vor Ort', $html);
        self::assertStringNotContainsString('Hauptstraße', $html);
        $who = ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'phone' => '', 'message' => '', 'kind' => 'place'];
        self::assertIsString($b->book($l, '2027-01-13', '10:00', $who, 'https://ws.example'));
        $l = $this->em()->find(BookingLink::class, $l->getId());
        $l->setKinds(['place']);
        self::assertArrayNotHasKey('2027-01-13', $this->slots($l), 'Only “in person”: the day cannot be booked');
    }

    public function testPageShowsNoReasons(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 11 * 60);
        $l = $this->link($anna);
        $this->event($anna, 'Geheimtermin', '2027-01-12 09:00', '2027-01-12 11:00');
        $page = $this->client->request('GET', '/book/'.$l->getToken());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Geheimtermin', $page->html());
        self::assertStringNotContainsString('eschäftigt', $page->html());
        self::assertSame(['11', '12', '13', '14', '15'], \array_slice($page->filter('.bkdays > a, .bkdays > span')->each(static fn ($n) => $n->text()), 0, 5));
        self::assertSame('12', $page->filter('.bkdays > span')->first()->text());
    }

    public function testCallbackBookingNeedsPhoneAndLinkStays(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 17 * 60);
        $l = $this->link($anna, ['phone']);
        $url = '/book/'.$l->getToken();
        $day = (string) array_key_first($this->slots($l));
        $time = $this->slots($l)[$day][0];

        $page = $this->client->request('GET', $url.'?day='.$day.'&time='.$time);
        self::assertResponseIsSuccessful();
        $form = $page->selectButton('Termin buchen')->form();
        $this->client->submit($form, ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'phone' => '']);
        self::assertStringContainsString('Bitte gib eine Telefonnummer an', (string) $this->client->getResponse()->getContent());

        $this->client->submit($form, ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'phone' => '0221 123456', 'message' => 'Bitte nachmittags']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Termin gebucht', $html);
        self::assertStringContainsString('Anna ruft dich unter <b>0221 123456</b> an.', $html);
        $ics = (string) $this->client->getCrawler()->filter('[data-download]')->attr('data-download');
        self::assertStringContainsString('SUMMARY:Erstberatung mit Anna', $ics);
        self::assertStringNotContainsString('mailto:', $ics, 'To save, not to answer');

        $this->em()->clear();
        $ev = $this->em()->getRepository(Event::class)->findOneBy([]);
        self::assertNotNull($ev);
        self::assertSame(['Erstberatung mit Lena Weber', 'Rückruf: 0221 123456'], [$ev->getTitle(), $ev->getLocation()]);
        self::assertTrue($ev->isBooked());
        self::assertSame(['kind' => 'booked'], $ev->getHostNews());
        self::assertStringContainsString('Bitte nachmittags', $ev->getNote());
        $guest = $this->em()->getRepository(EventGuest::class)->findOneBy(['event' => $ev]);
        self::assertSame(['lena@beispiel.example', 'yes'], [$guest?->getEmail(), $guest?->getStatus()]);

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
    }

    public function testGuestChoosesKindAndSeesAddress(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 17 * 60);
        $l = $this->link($anna, ['video', 'place']);
        $l->setVideoUrl('https://meet.example/anna');
        $this->em()->flush();
        $b = static::getContainer()->get(Booking::class);
        $day = (string) array_key_first($b->slots($l));
        $time = $b->slots($l)[$day][0];
        $page = $this->client->request('GET', '/book/'.$l->getToken().'?day='.$day.'&time='.$time);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Hauptstraße 5, 50667 Köln', $html, 'Address already before booking');
        self::assertStringNotContainsString('meet.example', $html, 'Video link only after booking');
        $form = $page->selectButton('Termin buchen')->form();
        $form['kind']->select('video');
        $this->client->submit($form, ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example']);
        self::assertStringContainsString('https://meet.example/anna', (string) $this->client->getResponse()->getContent());
        $this->em()->clear();
        $ev = $this->em()->getRepository(Event::class)->findOneBy([]);
        self::assertSame(['Erstberatung mit Lena Weber', 'https://meet.example/anna'], [$ev?->getTitle(), $ev?->getLocation()]);
    }

    public function testMaxPerDayClosesTheDay(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 17 * 60);
        $l = $this->link($anna);
        $l->setMaxPerDay(1);
        $this->em()->flush();
        $b = static::getContainer()->get(Booking::class);
        $day = (string) array_key_first($b->slots($l));
        $time = $b->slots($l)[$day][0];
        $who = ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'phone' => '', 'message' => '', 'kind' => 'video'];
        self::assertIsArray($b->book($l, $day, $time, $who, 'https://ws.example'));
        self::assertArrayNotHasKey($day, $b->slots($l), 'The day is full');
        self::assertNotEmpty($b->slots($l));
        $this->em()->remove($l);
        $this->em()->flush();
        $this->em()->clear();
        $ev = $this->em()->getRepository(Event::class)->findOneBy([]);
        self::assertTrue($ev?->isBooked());
        self::assertNull($ev?->getBookingLink());
    }

    public function testHoneypotAndTakenTimesAreRejected(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 17 * 60);
        $l = $this->link($anna);
        $b = static::getContainer()->get(Booking::class);
        $day = (string) array_key_first($b->slots($l));
        $time = $b->slots($l)[$day][0];
        $form = $this->client->request('GET', '/book/'.$l->getToken().'?day='.$day.'&time='.$time)->selectButton('Termin buchen')->form();

        $this->client->submit($form, ['first' => 'Bot', 'last' => 'Bot', 'email' => 'bot@beispiel.example', 'website' => 'http://spam.example']);
        self::assertStringContainsString('Das hat nicht geklappt.', (string) $this->client->getResponse()->getContent());

        $start = new \DateTimeImmutable($day.' '.$time);
        $owner = $this->em()->find(Member::class, $anna->getId());
        self::assertNotNull($owner);
        $this->em()->persist(new Event($owner, 'Dazwischen', $start, $start->modify('+30 minutes')));
        $this->em()->flush();
        $this->client->submit($form, ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example']);
        self::assertStringContainsString('Diese Zeit ist inzwischen vergeben.', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $this->em()->getRepository(Event::class)->findAll());
    }

    public function testVisitsLeaveNoSession(): void
    {
        $l = $this->link($this->member('anna'));
        $url = '/book/'.$l->getToken().'?day=2027-01-12&time=';
        $form = $this->client->request('GET', $url.'10:00')->selectButton('Termin buchen')->form();
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        $who = ['first' => 'Lena', 'last' => 'Weber', 'email' => 'lena@beispiel.example', 'kind' => 'video'];
        foreach (['', '1.x', (time() + 100).'.'.str_repeat('a', 64), $form->getValues()['_token']] as $stamp) {
            $this->client->request('POST', $url.'11:00', $who + ['_token' => $stamp]);
            self::assertStringContainsString('Die Seite war zu lange offen.', (string) $this->client->getResponse()->getContent());
        }
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        $this->client->submit($form, $who);
        self::assertStringContainsString('Termin gebucht', (string) $this->client->getResponse()->getContent());
    }

    /** The confirmation goes to an unverified address: nobody should be able to flood mailboxes or send advertising with it */
    public function testBookingPageIsNoMailRelay(): void
    {
        $l = $this->link($this->member('anna'));
        $id = (int) $l->getId();
        $try = function (string $email, string $first = 'Lena', string $ip = '127.0.0.1') use (&$id): string {
            $l = $this->em()->find(BookingLink::class, $id) ?? throw new \LogicException();
            $day = (string) array_key_first($this->slots($l));
            $form = $this->client->request('GET', '/book/'.$l->getToken().'?day='.$day.'&time='.$this->slots($l)[$day][0])->selectButton('Termin buchen')->form();
            $this->client->submit($form, ['first' => $first, 'last' => 'Weber', 'email' => $email], ['REMOTE_ADDR' => $ip]);
            preg_match('#<div class="err" role="alert">(.*?)</div>#', (string) $this->client->getResponse()->getContent(), $m);

            return $m[1] ?? 'ok';
        };
        foreach (['Gewinn https://evil.example', 'evil.com', '<b>', 'a@b.de', 'www.evil'] as $name) {
            self::assertStringContainsString('nur deinen Namen', $try('x@beispiel.example', $name), $name);
        }
        self::assertSame(['ok', 'ok'], [$try('opfer@beispiel.example', 'Dr. Jean-Luc O’Neill'), $try('Opfer+1@beispiel.example')]);
        self::assertStringContainsString('schon Termine gebucht', $try('opfer+2@beispiel.example'));
        for ($i = 0; $i < 8; ++$i) {
            self::assertSame('ok', $try("kunde$i@beispiel.example"), (string) $i);
        }
        self::assertStringContainsString('Zu viele Versuche', $try('kunde9@beispiel.example'), 'Ten per hour and link');
        self::assertCount(10, $this->em()->getRepository(Event::class)->findAll());
        // A whole IPv6 network counts as one visitor
        $l = $this->link($this->em()->getRepository(Member::class)->findOneBy([]) ?? throw new \LogicException());
        $id = (int) $l->getId();
        $say = [];
        for ($i = 0; $i < 11; ++$i) {
            $say[] = $try('kein-name', 'Lena', "2a01:4f8:1:2::$i");
        }
        self::assertStringContainsString('gültige E-Mail-Adresse', $say[9]);
        self::assertStringContainsString('Zu viele Versuche', $say[10]);
        self::assertStringContainsString('gültige E-Mail-Adresse', $try('kein-name', 'Lena', '2a01:4f8:1:3::1'));
        // A header anyone can send does not lift the limit, it only raises it
        $limits = static::getContainer()->get(\App\Calendar\BookingLimits::class);
        $r = \Symfony\Component\HttpFoundation\Request::create('/', server: ['REMOTE_ADDR' => '93.184.216.34', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']);
        $ok = 0;
        while ($ok < 100 && $limits->visitor($r)) {
            ++$ok;
        }
        self::assertSame(60, $ok);
    }

    public function testNamesAndLinks(): void
    {
        $is = \App\Calendar\BookingLimits::isName(...);
        foreach (['Lena', 'J.De Vries', 'A.de Jong', 'Prof.De Jong', 'J.R.R.', 'O’Neill', 'Dr. Io Li', 'M.Me'] as $name) {
            self::assertTrue($is($name), $name);
        }
        foreach (['evil.com', 'Jetzt gewinn.de', 'evil.shop kaufen', 'http://x', 'www.x', 'a@b', 'evil.de/x', '<b>'] as $name) {
            self::assertFalse($is($name), $name);
        }
    }

    public function testOfferedTimesFollowTheClock(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 11 * 60);
        $l = $this->link($anna);
        $b = static::getContainer()->get(Booking::class);
        self::assertSame(['09:00', '09:30', '10:00', '10:30'], $b->offered($l)['2027-01-11']);
        $dir = static::getContainer()->getParameter('kernel.cache_dir').'/pools'.($_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN') ?: '');
        $count = static fn () => \count(array_filter(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))), static fn (\SplFileInfo $f) => $f->isFile()));
        $files = $count();
        foreach (['09:10' => ['09:30', '10:00', '10:30'], '10:15' => ['10:30']] as $time => $free) {
            Clock::set("2027-01-11 $time");
            self::assertSame($free, $b->offered($l)['2027-01-11']);
        }
        Clock::set('2027-01-11 12:00');
        self::assertArrayNotHasKey('2027-01-11', $b->offered($l));
        self::assertSame($files, $count(), 'Not one file per minute');
    }

    /** The page was open overnight: the answer still counts, the link itself is the credential */
    public function testAnsweringLateStillCounts(): void
    {
        $ev = $this->event($this->member('anna'), 'Runde', '2027-01-13 10:00', '2027-01-13 10:30');
        $this->em()->persist($g = new EventGuest($ev, 'lena@beispiel.example', 'Lena', $token = str_repeat('ef', 16)));
        $this->em()->flush();
        $this->client->request('POST', '/reply/'.$token, ['status' => 'yes', '_token' => '1.alt']);
        self::assertStringContainsString('deine Antwort ist gespeichert', (string) $this->client->getResponse()->getContent());
        $this->em()->clear();
        self::assertSame('yes', $this->em()->find(EventGuest::class, $g->getId())?->getStatus());
    }

    public function testDeletedLinkIsGone(): void
    {
        $anna = $this->member('anna');
        $l = $this->link($anna);
        $token = $l->getToken();
        $this->client->request('GET', '/book/'.$token);
        self::assertResponseIsSuccessful();
        $this->em()->remove($l);
        $this->em()->flush();
        $this->client->request('GET', '/book/'.$token);
        self::assertResponseStatusCodeSame(410);
    }

    public function testBookedEventCarriesTheBlockerUntilOpened(): void
    {
        $anna = $this->member('anna');
        $l = $this->link($anna);
        $l->setBlocker(30);
        $this->em()->flush();
        $form = $this->client->request('GET', '/book/'.$l->getToken().'?day=2027-01-12&time=10:00')->selectButton('Termin buchen')->form();
        $this->client->submit($form, ['first' => 'Mara', 'last' => 'Lind', 'email' => 'mara@beispiel.example']);
        self::assertStringContainsString('Termin gebucht', (string) $this->client->getResponse()->getContent());
        $this->client->submit($form, ['first' => 'Mara', 'last' => 'Lind', 'email' => 'mara@beispiel.example']);
        self::assertStringContainsString('inzwischen vergeben', (string) $this->client->getResponse()->getContent());

        $this->client->loginUser($anna);
        $e = $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18')['events'];
        self::assertCount(1, $e);
        self::assertSame(['Erstberatung mit Mara Lind', ['kind' => 'booked'], 30, 600, 'yes'], [$e[0]['title'], $e[0]['news'], $e[0]['blocker'], $e[0]['start'], $e[0]['guests'][0]['status']]);
        $this->ok('POST', '/api/events/'.$e[0]['id'].'/seen');
        self::assertNull($this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-01-18')['events'][0]['news']);
    }

    public function testMovedBookingIsConfirmedOrDeclined(): void
    {
        $anna = $this->member('anna');
        $ev = $this->event($anna, 'Erstberatung', '2027-01-13 10:00', '2027-01-13 10:30');
        $ev->setBookingLink($this->link($anna));
        $token = str_repeat('cd', 16);
        $this->em()->persist($g = new EventGuest($ev, 'lena@beispiel.example', 'Lena', $token));
        $this->em()->flush();
        $page = $this->client->request('GET', '/reply/'.$token);
        $this->client->submit($page->selectButton('Neue Zeit passt')->form());
        $this->em()->clear();
        self::assertSame('yes', $this->em()->find(EventGuest::class, $g->getId())?->getStatus());
        // Declined from a calendar app: senders can be forged, so the event stays and Anna is told
        $ev = $this->em()->find(Event::class, $ev->getId());
        $ics = "BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:".$ev->getIcalUid()."\r\nATTENDEE;PARTSTAT=DECLINED:mailto:lena@beispiel.example\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        self::assertSame(1, static::getContainer()->get(\App\Calendar\GuestInvites::class)->applyReply($ev, $ics, 'lena@beispiel.example'));
        self::assertNull($ev->getCancelledAt());
        self::assertSame(['kind' => 'declined', 'who' => 'Lena', 'day' => '2027-01-13', 'series' => ''], $ev->getHostNews());
    }

    public function testOwnLinksViaApi(): void
    {
        $anna = $this->member('anna');
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $new = ['title' => 'Beratung', 'kinds' => ['phone']];
        foreach ([['title' => ''], ['kinds' => []], ['kinds' => ['video'], 'videoUrl' => 'meet.example'], ['kinds' => ['place']], ['weekdays' => []], ['from' => 600, 'to' => 540], ['duration' => 7], ['blocker' => 10]] as $bad) {
            $this->refused(422, 'POST', '/api/booking-links', $bad + $new);
        }
        $l = $this->api('POST', '/api/booking-links', ['kinds' => ['place', 'phone', 'x'], 'address' => 'Hauptstraße 5, Köln', 'videoUrl' => 'https://nicht-gewaehlt.example', 'duration' => 45, 'blocker' => 15, 'lead' => 2, 'maxPerDay' => 3] + $new);
        self::assertSame(201, $this->httpStatus());
        self::assertSame([['phone', 'place'], 'Hauptstraße 5, Köln', '', 45, 15, 2, 3, null, null, null], [$l['kinds'], $l['address'], $l['videoUrl'], $l['duration'], $l['blocker'], $l['lead'], $l['maxPerDay'], $l['weekdays'], $l['from'], $l['to']]);
        self::assertMatchesRegularExpression('#/book/[a-f0-9]{24}$#', $l['url']);

        $u = $this->ok('PUT', '/api/booking-links/'.$l['id'], ['title' => 'Kurzberatung', 'weekdays' => [0, 6], 'from' => 600, 'to' => 720] + $new);
        self::assertSame([$l['url'], 'Kurzberatung', [0], 600, 720], [$u['url'], $u['title'], $u['weekdays'], $u['from'], $u['to']]);

        $this->api('POST', '/api/booking-links', $new);
        $this->api('POST', '/api/booking-links', $new);
        $this->refused(409, 'POST', '/api/booking-links', $new, 'Höchstens drei');
        self::assertCount(3, $this->ok('GET', '/api/booking-links')['links']);

        $this->client->loginUser($ben);
        self::assertSame([], $this->ok('GET', '/api/booking-links')['links']);
        $this->refused(404, 'PUT', '/api/booking-links/'.$l['id'], $new);
        $this->refused(404, 'DELETE', '/api/booking-links/'.$l['id']);
        $this->client->restart();
        foreach ([['GET', ''], ['POST', ''], ['PUT', '/'.$l['id']], ['DELETE', '/'.$l['id']]] as [$m, $path]) {
            $this->refused(302, $m, '/api/booking-links'.$path, 'GET' === $m ? null : []);
        }

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/booking-links/'.$l['id']);
        self::assertSame(204, $this->httpStatus());
        $this->client->request('GET', parse_url($l['url'], PHP_URL_PATH));
        self::assertResponseStatusCodeSame(410);
    }

    public function testGuestCancellationRemovesBookedEvent(): void
    {
        $anna = $this->member('anna');
        $l = $this->link($anna);
        $ev = $this->event($anna, 'Erstberatung mit Lena Weber', '2027-01-13 10:00', '2027-01-13 10:30');
        $ev->setBookingLink($l);
        $token = str_repeat('ab', 16);
        $this->em()->persist($ev);
        $this->em()->persist(new EventGuest($ev, 'lena@beispiel.example', 'Lena', $token));
        $this->em()->flush();
        $this->em()->remove($l);
        $this->em()->flush();

        $page = $this->client->request('GET', '/reply/'.$token.'?s=no');
        $this->client->submit($page->selectButton('Termin absagen')->form());
        self::assertStringContainsString('Der Termin ist abgesagt.', (string) $this->client->getResponse()->getContent());
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Event::class, $ev->getId())?->getCancelledAt());
    }

    public function testEachWeekdayHasItsOwnHours(): void
    {
        $anna = $this->member('anna');
        $anna->setHoursOn(1, 600, 660);
        $anna->setHoursOn(2, 840, 930);
        $slots = $this->slots($this->link($anna, lead: 1));
        self::assertSame([['10:00', '10:30'], ['14:00', '14:30', '15:00'], '09:00'], [$slots['2027-01-12'], $slots['2027-01-13'], $slots['2027-01-14'][0]]);
    }
}
