<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\MemberSession;
use App\Entity\PushDevice;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;
use App\Push\Push;
use App\Push\PushDevices;
use App\Tasks\Clock;
use App\Tests\Support\PushBrowser;

/** Delivered to a small receiver on this machine, never to real services. */
final class PushTest extends WorkspaceTestCase
{
    /** @var resource|null */
    private $server;
    private string $log = '';
    private Member $anna;
    private Member $ben;
    private PushBrowser $browser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->ben = $this->member('ben');
        $this->browser = new PushBrowser();
        $this->listen();
    }

    protected function tearDown(): void
    {
        $this->stop();
        parent::tearDown();
    }

    private function listen(string $codes = '201'): void
    {
        $this->stop();
        $this->log = sys_get_temp_dir().'/ws-push-'.bin2hex(random_bytes(6));
        touch($this->log);
        $p = proc_open([\PHP_BINARY, __DIR__.'/../Support/push-server.php', $this->log, $codes], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        $this->server = $p;
        $_ENV['PUSH_RECEIVER'] = trim((string) fgets($pipes[1]));
    }

    private function stop(): void
    {
        unset($_ENV['PUSH_RECEIVER']);
        if (null !== $this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            @unlink($this->log);
            $this->server = null;
        }
    }

    private function device(Member $m, ?PushBrowser $b = null, string $session = 's'): PushBrowser
    {
        $b ??= $this->browser;
        static::getContainer()->get(PushDevices::class)->register($this->em()->find(Member::class, $m->getId()) ?? throw new \LogicException(), $b->endpoint, $b->p256dh, $b->auth, $session, 'Firefox');

        return $b;
    }

    /** @return list<array<string, mixed>> what arrived during this run, decrypted */
    private function cron(string $at, ?PushBrowser $b = null): array
    {
        Clock::set($at);
        file_put_contents($this->log, '');
        $this->em()->clear();
        static::getContainer()->get(Push::class)->run(Clock::now());

        return $this->got($b);
    }

    /** @return list<array<string, mixed>> */
    private function got(?PushBrowser $b = null): array
    {
        $b ??= $this->browser;
        $out = [];
        foreach (file($this->log, \FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            $x = json_decode($l, true);
            if ($x['head']['x-endpoint'] === $b->endpoint) {
                $out[] = json_decode($b->read((string) base64_decode($x['body'], true)), true) + ['head' => $x['head']];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $x */
    private function event(Member $m, array $x = []): int
    {
        $this->client->loginUser($this->em()->find(Member::class, $m->getId()) ?? $m);

        return $this->ok('POST', '/api/events', $x + ['title' => 'Kundentermin Wolf', 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60, 'reminder' => 15, 'location' => 'Köln'])['event']['id'] ?? $this->last();
    }

    private function last(): int { return (int) $this->em()->createQuery('SELECT MAX(e.id) FROM '.Event::class.' e')->getSingleScalarResult(); }

    public function testReminderArrivesOnceAndOnTime(): void
    {
        $this->device($this->anna);
        $id = $this->event($this->anna);
        self::assertSame([], $this->cron('2027-01-12 09:44'));
        $r = $this->cron('2027-01-12 09:45');
        self::assertCount(1, $r);
        self::assertSame(['Kundentermin Wolf', '10:00 · In 15 Minuten · Köln', "/calendar?event=$id&day=2027-01-12", 'de'], [$r[0]['title'], $r[0]['body'], $r[0]['url'], $r[0]['lang']]);
        self::assertSame(['900', 'high', 'aes128gcm'], [$r[0]['head']['ttl'], $r[0]['head']['urgency'], $r[0]['head']['content-encoding']]);
        self::assertStringStartsWith('vapid t=', $r[0]['head']['authorization']);
        self::assertSame([], $this->cron('2027-01-12 09:45'), 'Second run in the same minute');
        self::assertSame([], $this->cron('2027-01-12 09:46'));
    }

    /** If the cron job pauses, the reminder arrives late, but not after more than 15 minutes */
    public function testLateCronJob(): void
    {
        $this->device($this->anna);
        $this->event($this->anna);
        $this->event($this->anna, ['title' => 'Mittag', 'start' => 720]);
        self::assertSame(['10:00 · In 8 Minuten · Köln'], array_column($this->cron('2027-01-12 09:52'), 'body'));
        self::assertSame([], $this->cron('2027-01-12 12:00'), 'More than 15 minutes late');
        $this->event($this->anna, ['title' => 'Abend', 'start' => 1080]);
        $this->listen('503,201');
        self::assertCount(1, $this->cron('2027-01-12 17:45'));
        self::assertSame(['Abend'], array_column($this->cron('2027-01-12 17:46'), 'title'));
        self::assertSame([], $this->cron('2027-01-12 17:47'));
        $this->event($this->anna, ['title' => 'Nacht', 'start' => 1200]);
        $this->listen('503');
        self::assertCount(1, $this->cron('2027-01-12 19:45'));
        self::assertCount(1, $this->cron('2027-01-12 19:59'));
        self::assertSame([], $this->cron('2027-01-12 20:00'));
    }

    public function testMovedSeriesAndCancelledEvents(): void
    {
        $this->device($this->anna);
        $id = $this->event($this->anna, ['repeat' => 'daily']);
        self::assertCount(1, $this->cron('2027-01-12 09:45'));
        self::assertCount(1, $this->cron('2027-01-13 09:45'), 'Every day');
        $this->client->loginUser($this->anna);
        $this->ok('PATCH', "/api/events/$id", ['occ' => '2027-01-14', 'scope' => 'one', 'start' => 900]);
        self::assertSame([], $this->cron('2027-01-14 09:45'));
        self::assertCount(1, $this->cron('2027-01-14 14:45'));
        $this->client->loginUser($this->anna);
        $this->ok('DELETE', "/api/events/$id?scope=following&occ=2027-01-15");
        self::assertSame([], $this->cron('2027-01-15 09:45'));
    }

    public function testPrivateEventsStayPrivate(): void
    {
        $this->device($this->anna);
        $b = $this->device($this->ben, new PushBrowser('web.push.apple.com'));
        $this->event($this->anna, ['title' => 'Kündigung Eva', 'location' => 'Anwalt', 'private' => true, 'with' => [$this->ben->getId()]]);
        self::assertSame([['Termin um 10:00', 'Neue Einladung · Dienstag, 12. Januar, 10:00']], array_map(static fn ($x) => [$x['title'], $x['body']], $this->cron('2027-01-11 09:01', $b)));
        $r = $this->cron('2027-01-12 09:45');
        self::assertSame(['Termin um 10:00', 'In 15 Minuten'], [$r[0]['title'], $r[0]['body']]);
        self::assertStringNotContainsString('Eva', (string) json_encode([$r, $this->got($b)]));
        self::assertCount(1, $this->got($b), 'Ben is reminded too');
    }

    public function testInvitationsChangesAndCancellations(): void
    {
        $b = $this->device($this->ben);
        $this->em()->find(Member::class, $this->ben->getId())?->setLanguage('en');
        $this->em()->flush();
        $id = $this->event($this->anna, ['with' => [$this->ben->getId()]]);
        $this->ok('PATCH', "/api/events/$id", ['start' => 660]);
        self::assertSame(['Anna invites you · Tuesday, 12 January, 11:00'], array_column($this->cron('2027-01-11 09:01', $b), 'body'));
        $this->client->loginUser($this->anna);
        $this->ok('PATCH', "/api/events/$id", ['start' => 720]);
        $this->ok('PATCH', "/api/events/$id", ['location' => 'Bonn']);
        self::assertSame(['New time, New place · Tuesday, 12 January, 12:00'], array_column($this->cron('2027-01-11 09:02', $b), 'body'));
        $this->client->loginUser($this->anna);
        $this->ok('PATCH', "/api/events/$id", ['start' => 780]);
        foreach ($this->em()->getRepository(EventAttendee::class)->findAll() as $a) {
            $a->see();
        }
        $this->em()->flush();
        self::assertSame([], $this->cron('2027-01-11 09:03', $b));
        $this->client->loginUser($this->anna);
        $this->ok('DELETE', "/api/events/$id");
        self::assertSame(['Cancelled · Tuesday, 12 January, 13:00'], array_column($this->cron('2027-01-11 09:04', $b), 'body'));
        self::assertSame([], $this->cron('2027-01-11 09:05', $b));
        $id = $this->event($this->anna, ['with' => [$this->ben->getId()]]);
        $this->ok('DELETE', "/api/events/$id");
        self::assertSame([], $this->cron('2027-01-11 09:06', $b));
    }

    public function testDeclinesReachTheHost(): void
    {
        $this->device($this->anna);
        $id = $this->event($this->anna, ['with' => [$this->ben->getId()]]);
        $this->client->loginUser($this->ben);
        $this->ok('POST', "/api/events/$id/decline", []);
        self::assertSame(['Ben hat abgesagt · Dienstag, 12. Januar, 10:00'], array_column($this->cron('2027-01-11 09:01'), 'body'));

        $b = $this->device($this->ben, new PushBrowser());
        $id = $this->event($this->anna, ['title' => 'Zweiter', 'with' => [$this->ben->getId()]]);
        $this->cron('2027-01-11 09:02');
        $ben = fn () => $this->client->loginUser($this->em()->find(Member::class, $this->ben->getId()) ?? $this->ben);
        $ben();
        $this->ok('POST', "/api/events/$id/decline", []);
        $this->ok('POST', "/api/events/$id/decline", ['back' => true]);
        self::assertSame([], $this->cron('2027-01-11 09:03'));
        $ben();
        $this->ok('POST', "/api/events/$id/decline", []);
        self::assertCount(1, $this->cron('2027-01-11 09:04'));
        $this->client->loginUser($this->em()->find(Member::class, $this->anna->getId()) ?? $this->anna);
        $this->ok('PATCH', "/api/events/$id", ['location' => 'Bonn']);
        self::assertSame([], $this->cron('2027-01-11 09:05', $b));
    }

    public function testCustomerCancelsBooking(): void
    {
        $this->device($this->anna);
        $b = $this->device($this->ben, new PushBrowser());
        $em = $this->em();
        $anna = $em->find(Member::class, $this->anna->getId()) ?? throw new \LogicException();
        $l = new \App\Entity\BookingLink($anna);
        $l->setTitle('Beratung');
        $em->persist($l);
        $em->flush();
        $res = static::getContainer()->get(\App\Calendar\Booking::class)->book($l, '2027-01-13', '10:00', ['first' => 'Kim', 'last' => 'Yu', 'email' => 'kim@example.de', 'phone' => '', 'message' => '', 'kind' => 'video'], 'http://localhost');
        self::assertIsArray($res);
        $em->persist(new EventAttendee($res[0], $em->find(Member::class, $this->ben->getId()) ?? throw new \LogicException()));
        $em->flush();
        self::assertSame(['Neue Buchung · Mittwoch, 13. Januar, 10:00'], array_column($this->cron('2027-01-11 09:01'), 'body'));
        $guest = $this->em()->getRepository(\App\Entity\EventGuest::class)->findOneBy([]) ?? throw new \LogicException();
        $guest->respond('no');
        static::getContainer()->get(\App\Calendar\GuestInvites::class)->declinedBooking($guest->getEvent(), $guest);
        $this->em()->flush();
        self::assertSame(['Kim Yu hat abgesagt · Mittwoch, 13. Januar, 10:00'], array_column($this->cron('2027-01-11 09:02'), 'body'));
        self::assertSame(['Abgesagt · Mittwoch, 13. Januar, 10:00'], array_column($this->got($b), 'body'));
    }

    public function testKindsAndMail(): void
    {
        $this->device($this->anna);
        $b = $this->device($this->ben, new PushBrowser());
        $box = new MailAccount(null, MailAccount::SHARED, 'Info', 'info@firma.example', '');
        $box->setServer('demo', 1, 'ssl', 'demo', 1, 'ssl', 'x');
        $this->em()->persist($box);
        $this->em()->persist(new SharedAccess($box, $this->em()->find(Member::class, $this->anna->getId()) ?? throw new \LogicException()));
        $this->em()->flush();
        $boxId = $box->getId();
        $demo = static fn (): DemoGateway => static::getContainer()->get(DemoGateway::class);
        $demo()->reset($box);
        $put = function (string $from, bool $seen = false) use ($demo, $boxId): void {
            $a = $this->em()->find(MailAccount::class, $boxId) ?? throw new \LogicException();
[, $name, $addr] = preg_match('/^(.+) <(.+)>$/', $from, $m) ? $m : ['', '', $from];
            $demo()->put($a, 'INBOX', ['from' => $name, 'fromAddr' => $addr, 'to' => [], 'cc' => [], 'subject' => 'Geheimes Angebot', 'date' => date(DATE_ATOM), 'seen' => $seen,
                'messageId' => bin2hex(random_bytes(4)).'@example.de', 'inReplyTo' => '', 'references' => [], 'html' => '<p>Text</p>', 'text' => 'Text', 'attachments' => []]);
        };
        $tick = function (string $at, PushBrowser $who): array {
            Clock::set($at);
            file_put_contents($this->log, '');
            $this->em()->clear();
            static::getContainer()->get(Push::class)->newMail($this->em()->getRepository(MailAccount::class)->findOneBy([]) ?? throw new \LogicException(), Clock::now());
            $this->em()->flush();

            return $this->cron($at, $who);
        };
        $put('Jens <jens@example.de>');
        self::assertSame([], $tick('2027-01-11 09:01', $this->browser), 'Off at first');
        $this->client->loginUser($this->anna);
        self::assertSame(['remind' => true, 'invite' => true, 'booking' => true, 'mail' => false], $this->ok('GET', '/api/push')['kinds']);
        self::assertSame(['remind' => false, 'invite' => true, 'booking' => true, 'mail' => true], $this->ok('PUT', '/api/push', ['mail' => true, 'remind' => false, 'chef' => true])['kinds']);
        self::assertSame([], $tick('2027-01-11 09:02', $this->browser), 'What was there before does not ring');
        $put('Lena Wolf <lena@example.de>');
        $put('Schon gelesen <s@example.de>', true);
        $put('Wir <info@firma.example>');
        $r = $tick('2027-01-11 09:03', $this->browser);
        self::assertSame([['Lena Wolf', 'Neue E-Mail in Info']], array_map(static fn ($x) => [$x['title'], $x['body']], $r));
        self::assertStringNotContainsString('Geheim', (string) json_encode($r));
        self::assertSame([], $this->got($b), 'Ben has no access');
        self::assertSame([], $tick('2027-01-11 09:04', $this->browser));
        $put('A <a@example.de>');
        $put('B <b@example.de>');
        self::assertSame(['2 neue E-Mails'], array_column($tick('2027-01-11 09:05', $this->browser), 'title'));
        $this->event($this->anna);
        self::assertSame([], $this->cron('2027-01-12 09:45'));
    }

    public function testRegisteringChecksAddressAndOwner(): void
    {
        $this->client->loginUser($this->anna);
        $sub = $this->browser->subscription();
        self::assertTrue($this->ok('POST', '/api/push/device', $sub)['on']);
        foreach (['https://127.0.0.1/x', 'http://fcm.googleapis.com/x', 'https://192.168.1.4/x', 'https://evil.example/x', ['x']] as $bad) {
            $this->refused(422, 'POST', '/api/push/device', ['endpoint' => $bad] + $sub);
        }
        $this->refused(422, 'POST', '/api/push/device', ['keys' => ['p256dh' => 'abc', 'auth' => $this->browser->auth]] + $sub);
        $this->refused(422, 'POST', '/api/push/device', ['keys' => 'x'] + $sub);
        self::assertCount(1, $this->em()->getRepository(PushDevice::class)->findAll());

        $this->client->loginUser($this->ben);
        $foreign = ['keys' => ['auth' => (new PushBrowser())->auth] + $sub['keys']] + $sub;
        $this->refused(422, 'POST', '/api/push/device', $foreign);
        self::assertFalse($this->ok('POST', '/api/push/device', $foreign + ['check' => true])['on']);
        $this->ok('DELETE', '/api/push/device', ['endpoint' => $sub['endpoint']]);
        $this->api('POST', '/api/push/test', ['endpoint' => $sub['endpoint']]);
        self::assertSame(404, $this->httpStatus());
        self::assertSame($this->anna->getId(), $this->em()->getRepository(PushDevice::class)->findAll()[0]->getMember()->getId());

        self::assertFalse($this->ok('POST', '/api/push/device', $sub + ['check' => true])['on']);
        self::assertCount(0, $this->em()->getRepository(PushDevice::class)->findAll());

        $this->ok('POST', '/api/push/device', $sub);
        $this->ok('POST', '/api/push/test', ['endpoint' => $sub['endpoint']]);
        self::assertSame(['Es klappt'], array_column($this->got(), 'title'));
    }

    public function testAtMostFiveDevicesAndInvalidOnesDisappear(): void
    {
        $all = array_map(fn () => $this->device($this->anna, new PushBrowser()), range(1, 6));
        self::assertCount(5, $this->em()->getRepository(PushDevice::class)->findAll());
        self::assertNull(static::getContainer()->get(PushDevices::class)->find($all[0]->endpoint), 'The oldest goes');
        $this->event($this->anna);
        $this->listen('410');
        self::assertCount(1, $this->cron('2027-01-12 09:45', $all[5]));
        self::assertCount(0, $this->em()->getRepository(PushDevice::class)->findAll());
    }

    public function testSigningOutEndsDelivery(): void
    {
        $devices = fn (): int => \count($this->em()->getRepository(PushDevice::class)->findAll());
        $this->client->loginUser($this->ben);
        $this->ok('POST', '/api/push/device', $this->browser->subscription());
        self::assertSame(1, $devices());
        $this->client->request('POST', '/logout');
        self::assertSame(0, $devices(), 'Signed out');

        $this->client->loginUser($this->ben);
        $s = new MemberSession('altes-handy', $this->em()->find(Member::class, $this->ben->getId()) ?? throw new \LogicException(), 'Android', true);
        $this->em()->persist($s);
        $this->em()->flush();
        $this->device($this->ben, null, 'altes-handy');
        $this->ok('DELETE', '/api/account/sessions/'.\App\Security\Devices::key($s));
        self::assertSame(0, $devices(), 'Device removed');
        // Session expired: still receives notifications, so it is listed and can be ended there
        $this->device($this->ben, null, 'abgelaufen');
        $row = array_values(array_filter($this->ok('GET', '/api/account')['sessions'], static fn ($x) => $x['push'] ?? false));
        self::assertCount(1, $row);
        $this->ok('DELETE', '/api/account/sessions/'.$row[0]['id']);
        self::assertSame(0, $devices());
        $mine = new PushBrowser();
        $this->ok('POST', '/api/push/device', $mine->subscription());
        $this->device($this->ben, null, 'woanders');
        $this->ok('DELETE', '/api/account/sessions');
        self::assertSame([$mine->endpoint], array_map(static fn (PushDevice $d) => $d->getEndpoint(), $this->em()->getRepository(PushDevice::class)->findAll()), 'Only this one stays');

        $this->client->getCookieJar()->clear();
        $this->client->loginUser($this->anna);
        $this->confirm();
        $this->ok('POST', '/api/admin/members/'.$this->ben->getId().'/reset');
        self::assertSame(0, $devices(), 'Access reset');
        $this->device($this->ben);
        $this->client->getCookieJar()->clear();
        $this->event($this->ben);
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($this->anna);
        $this->ok('DELETE', '/api/admin/members/'.$this->ben->getId().'?takeover='.$this->anna->getId());
        self::assertSame(0, $devices(), 'Person removed');
        self::assertSame([], $this->cron('2027-01-12 09:45'));
    }

    public function testCronJobDelivers(): void
    {
        $this->device($this->anna);
        $this->event($this->anna);
        Clock::set('2027-01-12 09:45');
        $cron = static::getContainer()->get(\App\Cron\CronRunner::class);
        self::assertContains('push', $cron->tick(Clock::now())['tasks']);
        self::assertNotContains('push', $cron->tick(Clock::now())['tasks']);
        self::assertCount(1, $this->got());
    }

    public function testNothingLeavesThisComputerOutsideProduction(): void
    {
        $this->stop();
        $http = new \Symfony\Component\HttpClient\MockHttpClient(static fn () => throw new \LogicException('Verbindung nach außen'));
        $c = static::getContainer();
        $d = new PushDevice($this->anna, $this->browser->endpoint);
        $d->seen($this->anna, $this->browser->p256dh, $this->browser->auth, 's', 'x');
        $courier = new \App\Push\Courier($http, $c->get(\App\Push\Vapid::class), $c->get('request_stack'), 'test');
        self::assertSame(['ok'], $courier->send([['device' => $d, 'body' => 'x', 'ttl' => 1, 'urgent' => false, 'topic' => 'x']]));
    }
}
