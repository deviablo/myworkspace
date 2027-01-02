<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\GuestInvites;
use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Mail\DemoGateway;

final class GuestInviteTest extends WorkspaceTestCase
{
    private function setUpAnna(): array
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = new MailAccount($anna, MailAccount::PROTECTED, 'Büro', 'anna@firma.example', 'Anna Test');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', 'anna@firma.example');
        $this->em()->persist($a);
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($a);
        $this->client->loginUser($anna);

        return [$anna, $a];
    }

    /** @return list<array<string, mixed>> */
    private function sent(MailAccount $a): array
    {
        $out = [];
        $list = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=Sent');
        foreach ($list['threads'] as $t) {
            foreach ($this->api('GET', '/api/mail/'.$a->getId().'/thread?folder=Sent&uids='.implode(',', $t['uids']))['messages'] as $m) {
                $this->client->request('GET', '/api/mail/'.$a->getId().'/body?folder=Sent&uid='.$m['uid']);
                $out[] = ['html' => (string) $this->client->getResponse()->getContent()] + $m;
            }
        }

        return $out;
    }

    private function ics(MailAccount $a, array $m): string
    {
        $att = array_values(array_filter($m['attachments'], static fn ($x) => str_ends_with($x['name'], '.ics')))[0];
        $this->client->request('GET', '/api/mail/'.$a->getId().'/attachment?folder=Sent&uid='.$m['uid'].'&index='.$att['index']);

        return (string) $this->client->getResponse()->getContent();
    }

    public function testGuestSeesHostInTitleOfBookedEvent(): void
    {
        [$anna] = $this->setUpAnna();
        $invites = static::getContainer()->get(GuestInvites::class);
        $ev = new Event($anna, 'Erstberatung mit Mara Lind', new \DateTimeImmutable('2027-01-13 10:00'), new \DateTimeImmutable('2027-01-13 10:30'));
        $g = new EventGuest($ev, 'mara@lind.example', 'Mara Lind', str_repeat('a', 32));
        self::assertSame('Erstberatung mit Mara Lind', $invites->title($ev, $g), 'Only for booked events');
        $l = new \App\Entity\BookingLink($anna);
        $l->setTitle('Erstberatung');
        $ev->setBookingLink($l);
        self::assertSame(['Erstberatung mit '.$anna->getName(), 'Erstberatung'], [$invites->title($ev, $g), $invites->title($ev, $g, false)]);
        $g->setLanguage('en');
        self::assertSame('Erstberatung with '.$anna->getName(), $invites->title($ev, $g));
        $ev->setTitle('Neuer Titel');
        self::assertSame('Neuer Titel', $invites->title($ev, $g));
    }

    public function testInvitationsComeFromTheMainMailbox(): void
    {
        [$anna, $a] = $this->setUpAnna();
        $b = new MailAccount($anna, MailAccount::PROTECTED, 'Zweites', 'zwei@firma.example', 'Anna');
        $b->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', 'zwei@firma.example');
        $b->setMain(true);
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $b->setSignature('<p>Viele Grüße</p><p><span data-color="blue">Anna &lt;Chefin&gt;</span></p><img src="'.$png.'" width="100">');
        $this->em()->persist($b);
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($b);
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $id = $this->ok('POST', '/api/events', ['title' => 'Treffen', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'gast@example.org']], 'guestAccount' => $a->getId()])['id'];
        self::assertCount(0, $this->sent($a), 'What the browser asks for does not count');
        $mail = $this->sent($b);
        self::assertCount(1, $mail);
        self::assertStringContainsString('Anna &lt;Chefin&gt;', $mail[0]['html']);
        self::assertStringContainsString('color:#2563a8', $mail[0]['html']);
        self::assertStringContainsString($png, $mail[0]['html'], 'The logo travels inside the email');

        foreach ([[$a, true], [$b, false]] as [$x, $on]) {
            $this->em()->find(MailAccount::class, $x->getId())?->setMain($on);
        }
        $this->em()->flush();
        $this->ok('PATCH', "/api/events/$id", ['day' => $day, 'start' => 660, 'minutes' => 60]);
        self::assertCount(2, $this->sent($b));
        $this->ok('POST', '/api/events', ['title' => 'Neu', 'day' => $day, 'start' => 800, 'minutes' => 30, 'guests' => [['email' => 'gast@example.org']]]);
        self::assertCount(1, $this->sent($a));
    }

    public function testInviteAnswerChangeAndCancel(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $r = $this->api('POST', '/api/events', ['title' => 'Abnahme Webseite', 'day' => $day, 'start' => 600, 'minutes' => 60, 'location' => 'Möller Bau',
            'guests' => [['email' => 'T.Moeller@moeller.example', 'name' => 'Thomas Möller'], ['email' => 'kein-adresse']]]);
        self::assertNull($r['warning']);
        $sent = $this->sent($a);
        self::assertCount(1, $sent);
        self::assertSame('Einladung: Abnahme Webseite', $sent[0]['subject']);
        self::assertSame('t.moeller@moeller.example', $sent[0]['to'][0]['addr']);
        $ics = $this->ics($a, $sent[0]);
        self::assertSame('Termin.ics', $sent[0]['attachments'][0]['name']);
        self::assertStringContainsString('METHOD:REQUEST', $ics);
        self::assertStringContainsString('LOCATION:Möller Bau', $ics);
        self::assertStringContainsString('mailto:t.moeller@moeller.example', $ics);
        self::assertMatchesRegularExpression('~/reply/([a-f0-9]{32})\?s(=|&#61;)yes~', $sent[0]['html']);
        preg_match('#/reply/([a-f0-9]{32})#', $sent[0]['html'], $m);

        // Opening the link saves nothing yet, only the click does
        $this->client->request('GET', '/reply/'.$m[1].'?s=yes');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Abnahme Webseite');
        $id = $r['id'];
        $ev = fn () => array_values(array_filter($this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day))->modify('+7 days')->format('Y-m-d'))['events'], static fn ($e) => $e['id'] === $id))[0];
        self::assertSame('open', $ev()['guests'][0]['status']);
        $crawler = $this->client->request('GET', '/reply/'.$m[1]);
        $this->client->submit($crawler->selectButton('Zusagen')->form(), ['status' => 'yes']);
        self::assertSelectorTextContains('.acard .alead', 'Zugesagt');
        self::assertSame('yes', $ev()['guests'][0]['status']);

        $this->api('PATCH', '/api/events/'.$id, ['day' => $day, 'start' => 840, 'minutes' => 60]);
        self::assertSame('open', $ev()['guests'][0]['status']);
        $upd = array_values(array_filter($this->sent($a), static fn ($x) => str_starts_with($x['subject'], 'Geändert')));
        self::assertCount(1, $upd);
        self::assertStringContainsString('SEQUENCE:1', $this->ics($a, $upd[0]));

        $this->em()->getRepository(EventGuest::class)->findOneBy([])?->respond('yes');
        $this->em()->flush();
        $this->api('PATCH', '/api/events/'.$id, ['location' => 'Halle 2']);
        self::assertSame('yes', $ev()['guests'][0]['status']);
        self::assertCount(2, array_filter($this->sent($a), static fn ($x) => str_starts_with($x['subject'], 'Geändert')));

        /** @var Event $entity */
        $entity = $this->em()->find(Event::class, $id);
        $reply = "BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:".$entity->getIcalUid()."\r\nATTENDEE;PARTSTAT=TENTATIVE;CN=Thomas\r\n :mailto:t.moeller@moeller.example\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        self::assertSame(1, static::getContainer()->get(GuestInvites::class)->applyReply($entity, $reply, 't.moeller@moeller.example'));
        $this->em()->flush();
        self::assertSame('maybe', $ev()['guests'][0]['status']);

        $this->api('PATCH', '/api/events/'.$id, ['guests' => []]);
        self::assertSame([], $ev()['guests']);
        $gone = array_values(array_filter($this->sent($a), static fn ($x) => str_starts_with($x['subject'], 'Abgesagt')));
        self::assertSame([1, 'Absage.ics'], [\count($gone), $gone[0]['attachments'][0]['name']]);
        $this->client->request('GET', '/reply/'.$m[1]);
        self::assertResponseStatusCodeSame(410);
    }

    public function testRepliesFromMailClientsAreReadFromInbox(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $id = $this->api('POST', '/api/events', ['title' => 'Planung Ä', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'gast@example.de']]])['id'];
        /** @var Event $entity */
        $entity = $this->em()->find(Event::class, $id);
        // Like Outlook: calendar part without a file name, subject differs from the title, address in capitals
        $ics = "BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:".$entity->getIcalUid()."\r\nSEQUENCE:0\r\nATTENDEE;PARTSTAT=ACCEPTED;CN=Gast:MAILTO:Gast@Example.de\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $gw = static::getContainer()->get(DemoGateway::class);
        @unlink(static::getContainer()->getParameter('kernel.cache_dir').'/guest-replies.json');
        $gw->put($a, 'INBOX', ['from' => 'Gast', 'fromAddr' => 'gast@example.de', 'to' => [], 'subject' => 'Angenommen: Planung', 'date' => (new \DateTimeImmutable('+1 minute'))->format(DATE_ATOM), 'seen' => false, 'messageId' => 'r1@x', 'text' => '', 'html' => '',
            'attachments' => [['name' => '', 'mime' => 'text/calendar', 'data' => base64_encode($ics)]]]);
        $invites = static::getContainer()->get(GuestInvites::class);
        self::assertSame(1, $invites->processReplies());
        $status = fn () => array_values(array_filter($this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day))->modify('+7 days')->format('Y-m-d'))['events'], static fn ($e) => $e['id'] === $id))[0]['guests'][0]['status'];
        self::assertSame('yes', $status());
        self::assertSame(0, $invites->processReplies());
    }

    public function testOnlyTheGuestCanAnswerAndBadMailsAreSkipped(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $id = $this->api('POST', '/api/events', ['title' => 'Planung', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'gast@example.de']]])['id'];
        $entity = $this->em()->find(Event::class, $id) ?? throw new \LogicException();
        $ics = static fn (string $s) => ['name' => '', 'mime' => 'text/calendar', 'data' => base64_encode("BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:".$entity->getIcalUid()."\r\nATTENDEE;PARTSTAT=$s:mailto:gast@example.de\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")];
        $gw = static::getContainer()->get(DemoGateway::class);
        $state = static::getContainer()->getParameter('kernel.cache_dir').'/guest-replies.json';
        @unlink($state);
        $put = static fn (string $from, array $atts, string $date = '+1 minute') => $gw->put($a, 'INBOX', ['from' => '', 'fromAddr' => $from, 'to' => [], 'subject' => 'Re', 'date' => 'Quatsch' === $date ? $date : (new \DateTimeImmutable($date))->format(DATE_ATOM), 'seen' => false, 'messageId' => 'r1@x', 'text' => '', 'html' => '', 'attachments' => $atts]);
        $put('dieb@evil.example', [$ics('DECLINED')]);
        $invites = static::getContainer()->get(GuestInvites::class);
        self::assertSame(0, $invites->processReplies());
        self::assertSame('open', $this->em()->getRepository(EventGuest::class)->findOneBy([])?->getStatus());
        // Noted before opening: if the run dies on this mail, the next one continues after it
        $last = (int) max(json_decode((string) file_get_contents($state), true));
        $put('kaputt@evil.example', [$ics('ACCEPTED')], 'Quatsch');
        $put('gast@example.de', [$ics('DECLINED')]);
        self::assertSame(0, $invites->processReplies());
        self::assertSame($last + 1, max(json_decode((string) file_get_contents($state), true)));
        self::assertSame(1, $invites->processReplies());
        self::assertSame('no', $this->em()->getRepository(EventGuest::class)->findOneBy([])?->getStatus());
        self::assertSame('gast@example.de', $entity->getHostNews()['who'] ?? null);
    }

    public function testOddNamesStillGetTheirInvitation(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        self::assertNull($this->ok('POST', '/api/events', ['title' => 'X', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'gast@example.de', 'name' => 'Lena <Einkauf>, "GmbH"']]])['warning']);
        self::assertSame(['name' => 'Lena <Einkauf>, "GmbH"', 'addr' => 'gast@example.de'], $this->sent($a)[0]['to'][0]);
    }

    public function testDeletingCancelsForGuests(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $id = $this->api('POST', '/api/events', ['title' => 'Workshop', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'gast@example.de']]])['id'];
        $this->api('DELETE', '/api/events/'.$id);
        $subjects = array_column($this->sent($a), 'subject');
        sort($subjects);
        self::assertSame(['Abgesagt: Workshop', 'Einladung: Workshop'], $subjects);
        self::assertSame(0, $this->em()->getRepository(EventGuest::class)->count([]));
    }

    public function testCalendarFileForGuests(): void
    {
        [, $a] = $this->setUpAnna();
        $ben = $this->member('ben');
        $this->api('POST', '/api/events', ['title' => 'Abstimmung', 'day' => '2027-01-31', 'start' => 600, 'minutes' => 60, 'repeat' => 'monthly', 'private' => true, 'until' => '2027-08-31', 'blocker' => 60, 'note' => 'Rabatt nicht erwähnen', 'with' => [$ben->getId()], 'guests' => [['email' => 'gast@example.de', 'name' => 'Gast']]]);
        $mail = $this->sent($a)[0];
        $ics = $this->ics($a, $mail);
        foreach (['Rabatt', 'Ben', 'Beschäftigt'] as $secret) {
            self::assertStringNotContainsString($secret, $ics);
            self::assertStringNotContainsString($secret, $mail['html']);
        }
        // Time zone included, or the series would be an hour off after the clocks change; starting on the 31st, shorter months use their last day
        self::assertStringContainsString('DTSTART;TZID=Europe/Berlin:20270131T100000', $ics);
        $cal = \Sabre\VObject\Reader::read($ics);
        self::assertInstanceOf(\Sabre\VObject\Component\VCalendar::class, $cal);
        $days = [];
        foreach ($cal->expand(new \DateTime('2027-01-01'), new \DateTime('2028-01-01'))->select('VEVENT') as $e) {
            $days[] = $e->DTSTART->getDateTime()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('m-d H:i');
        }
        self::assertSame(['01-31 10:00', '02-28 10:00', '03-31 10:00', '04-30 10:00', '05-31 10:00', '06-30 10:00', '07-31 10:00', '08-31 10:00'], $days);
    }

    public function testSplittingASeriesKeepsGuests(): void
    {
        [, $a] = $this->setUpAnna();
        $id = $this->ok('POST', '/api/events', ['title' => 'Serie', 'day' => '2027-02-01', 'start' => 600, 'minutes' => 60, 'repeat' => 'weekly', 'guests' => [['email' => 'gast@example.de']]])['id'];
        $new = $this->ok('PATCH', "/api/events/$id", ['scope' => 'following', 'occ' => '2027-02-15', 'start' => 660])['id'];
        self::assertNotSame($id, $new);
        $subjects = array_column($this->sent($a), 'subject');
        sort($subjects);
        self::assertSame(['Einladung: Serie', 'Geändert: Serie', 'Geändert: Serie'], $subjects);
        self::assertSame(2, $this->em()->getRepository(EventGuest::class)->count([]));
        $this->ok('DELETE', "/api/events/$new?scope=one&occ=2027-02-22");
        $this->ok('DELETE', "/api/events/$id?scope=following&occ=2027-02-01");
        self::assertSame(1, $this->em()->getRepository(EventGuest::class)->count([]));
    }

    public function testNeedsOwnMailAccount(): void
    {
        $this->client->loginUser($this->member('ben'));
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $r = $this->api('POST', '/api/events', ['title' => 'X', 'day' => $day, 'start' => 600, 'minutes' => 60, 'guests' => [['email' => 'gast@example.de']]]);
        self::assertStringContainsString('eigenes Postfach', (string) $r['warning']);
        self::assertNull($this->ok('PATCH', '/api/events/'.$r['id'], ['guests' => []])['warning']);
        self::assertSame(0, $this->em()->getRepository(EventGuest::class)->count([]));
    }
}
