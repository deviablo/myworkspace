<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class AdminTest extends WorkspaceTestCase
{
    public function testWorkspaceHasRoomForTenPeople(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        foreach (['Ben', 'Clara', 'Eva', 'David', 'Lena', 'Max', 'Tom', 'Ina', 'Jan'] as $name) {
            $r = $this->api('POST', '/api/admin/invitations', ['name' => $name]);
            self::assertSame(200, $this->httpStatus(), $name);
            self::assertStringContainsString('/invite/', $r['link']);
        }
        $r = $this->api('POST', '/api/admin/invitations', ['name' => 'Mia']);
        self::assertSame(422, $this->httpStatus());
        self::assertSame('Alle zehn Plätze sind belegt.', $r['error']);
    }

    /** Accepts the invitation up to the second factor; from then on the member exists */
    private function acceptAs(string $path, string $password): void
    {
        foreach ([[], ['password' => $password]] as $x) {
            $c = $this->client->request('GET', $path);
            $this->client->request('POST', $path, $x + ['login' => 'chef', '_token' => $c->filter('[name=_token]')->attr('value')]);
        }
    }

    public function testOnlyAdminCannotBeDemotedOrRemoved(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $r = $this->api('PATCH', '/api/admin/members/'.$anna->getId(), ['role' => 'user']);
        self::assertSame(422, $this->httpStatus());
        self::assertStringContainsString('einzige Admin', $r['error']);
        $this->api('DELETE', '/api/admin/members/'.$anna->getId());
        self::assertSame(422, $this->httpStatus());
    }

    public function testWorkspaceSettings(): void
    {
        $this->setToday('2027-01-11 10:00');
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $r = $this->ok('PUT', '/api/admin/settings', ['holidayState' => 'Bayern', 'language' => 'en', 'accent' => '#2F6FDB']);
        self::assertSame(['Bayern', 'en', '#2f6fdb'], [$r['holidayState'], $r['language'], $r['accent']]);
        self::assertSame(['good_friday', 'easter_monday', 'labour_day', 'ascension', 'whit_monday'], array_column($r['holidays'], 'key'));
        self::assertSame('2027-03-26', $r['holidays'][0]['day']);
        foreach ([['holidayState' => 'Mallorca'], ['language' => 'fr'], ['accent' => 'rot'], ['accent' => ['x']]] as $bad) {
            $this->api('PUT', '/api/admin/settings', $bad);
            self::assertSame(422, $this->httpStatus());
        }
        self::assertSame('Bayern', $this->ok('GET', '/api/admin/workspace')['holidayState']);
    }

    public function testMailboxesAndSignatureCanBePreparedForInvitedPeople(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $demo = ['imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x'];
        $link = $this->api('POST', '/api/admin/invitations', ['name' => 'Ben Roth'])['link'];
        $inv = $this->api('GET', '/api/admin/workspace')['invitations'][0]['id'];

        $box = $this->api('POST', '/api/admin/invitations/'.$inv.'/accounts', ['name' => 'Büro', 'address' => 'ben@firma.example'] + $demo);
        self::assertSame($inv, $box['invitation']);
        $this->api('PATCH', '/api/admin/invitations/'.$inv, ['signature' => "Ben Roth\nFirma"]);
        $shared = $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'members' => [$anna->getId()], 'invited' => [$inv]] + $demo);
        self::assertSame([$inv], $shared['invited']);
        self::assertSame('<p>Ben Roth</p><p>Firma</p>', $this->api('GET', '/api/admin/workspace')['invitations'][0]['signature']);

        $this->client->request('POST', '/logout');
        self::assertSame('"cache"', $this->client->getResponse()->headers->get('Clear-Site-Data'));
        self::assertResponseRedirects();
        $this->acceptAs((string) parse_url($link, PHP_URL_PATH), 'ben-passwort-123');
        $ben = $this->em()->getRepository(Member::class)->findOneBy(['login' => 'ben']);
        self::assertNotNull($ben);
        $this->em()->clear();
        $this->client->loginUser($this->em()->find(Member::class, $ben->getId()));
        $acc = $this->api('GET', '/api/mail/accounts');
        self::assertSame(['Büro', 'Info'], array_column($acc, 'name'));
        self::assertSame("Ben Roth\nFirma", $this->signature($acc[0]['id']));
    }

    public function testWithdrawnInvitationRemovesPreparedMailboxes(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben Roth']);
        $inv = $this->api('GET', '/api/admin/workspace')['invitations'][0]['id'];
        $this->api('POST', '/api/admin/invitations/'.$inv.'/accounts', ['address' => 'ben@firma.example', 'imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x']);
        self::assertCount(1, $this->api('GET', '/api/admin/accounts'));
        $this->api('DELETE', '/api/admin/invitations/'.$inv);
        self::assertSame([], $this->api('GET', '/api/admin/accounts'));
    }

    public function testUsernames(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $suggest = fn (string $n) => $this->ok('GET', '/api/admin/login?name='.rawurlencode($n))['login'];
        self::assertSame(['lukas', 'joerg', 'zoe', ''], [$suggest('Lukas Wirth'), $suggest('  Jörg  '), $suggest('Zoé Ångström'), $suggest('李')]);
        self::assertSame('lukas', $this->ok('POST', '/api/admin/invitations', ['name' => 'Lukas Wirth'])['login']);
        self::assertSame(['lukas.gross', 'lukas2'], [$suggest('Lukas Groß'), $suggest('Lukas')]);
        foreach ([['lukas', 'schon vergeben'], ['Anna', 'schon vergeben'], ['x', '2 bis 40']] as [$login, $why]) {
            $r = $this->api('POST', '/api/admin/invitations', ['name' => 'Neu', 'login' => $login]);
            self::assertSame(422, $this->httpStatus());
            self::assertStringContainsString($why, $r['error']);
        }
        $inv = $this->ok('GET', '/api/admin/workspace')['invitations'][0];
        $this->confirm();
        $this->ok('PATCH', '/api/admin/invitations/'.$inv['id'], ['login' => 'lukas', 'name' => 'Lukas W.', 'role' => 'admin']);
        $this->api('PATCH', '/api/admin/members/'.$anna->getId(), ['login' => 'lukas']);
        self::assertSame(422, $this->httpStatus());

        $this->ok('PATCH', '/api/admin/members/'.$anna->getId(), ['login' => 'Anna.Kern']);
        self::assertSame('anna.kern', $this->ok('GET', '/api/account')['login']);
        $this->client->request('POST', '/logout');
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna.kern', 'password' => 'test-passwort-123']));
        self::assertStringNotContainsString('/login', (string) ($this->client->getResponse()->headers->get('Location') ?? '/login'), 'The new name applies');
    }

    public function testColorsAreUniqueAndSwap(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $this->ok('POST', '/api/admin/invitations', ['name' => 'Ben']);
        $this->ok('POST', '/api/admin/invitations', ['name' => 'Clara']);
        $colors = fn (): array => array_column([...($w = $this->ok('GET', '/api/admin/workspace'))['members'], ...$w['invitations']], 'color', 'first');
        $was = $colors();
        self::assertCount(3, array_unique($was));
        $this->ok('PATCH', '/api/admin/members/'.$anna->getId(), ['color' => $was['Ben']]);
        self::assertSame(['Anna' => $was['Ben'], 'Ben' => $was['Anna'], 'Clara' => $was['Clara']], $colors());
    }

    public function testRenewedInvitation(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $old = $this->ok('POST', '/api/admin/invitations', ['name' => 'Ben']);
        $this->ok('PATCH', '/api/admin/invitations/'.$old['id'], ['signature' => 'Ben']);
        $new = $this->ok('POST', '/api/admin/invitations/'.$old['id'].'/link');
        $this->client->request('GET', (string) parse_url($old['link'], PHP_URL_PATH));
        self::assertResponseStatusCodeSame(410);
        $crawler = $this->client->request('GET', (string) parse_url($new['link'], PHP_URL_PATH));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name=login]'));
        $this->acceptAs((string) parse_url($new['link'], PHP_URL_PATH), 'ben-passwort-123');
        self::assertNull($this->em()->getRepository(Member::class)->findOneBy(['login' => 'chef']));
        self::assertSame('Ben', $this->em()->getRepository(Member::class)->findOneBy(['login' => 'ben'])?->getSignature());
    }

    public function testEveryAdminAddressRefusesMembersAndStrangers(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $urls = [];
        foreach (static::getContainer()->get('router')->getRouteCollection() as $route) {
            if (str_starts_with($route->getPath(), '/api/admin')) {
                foreach ($route->getMethods() as $m) {
                    $urls[] = [$m, strtr($route->getPath(), ['{id}' => str_contains((string) $route->getRequirement('id'), 'a-f') ? str_repeat('a', 32) : (string) $ben->getId(), '{aid}' => '1'])];
                }
            }
        }
        self::assertGreaterThan(20, \count($urls));
        foreach (['Mitglied' => 403, 'abgemeldet' => 302] as $who => $status) {
            'Mitglied' === $who ? $this->client->loginUser($ben) : $this->client->getCookieJar()->clear();
            foreach ($urls as [$m, $u]) {
                $this->api($m, $u, 'GET' === $m ? null : ['role' => 'admin', 'name' => 'X']);
                self::assertSame($status, $this->httpStatus(), "$who: $m $u");
            }
        }
        $this->em()->clear();
        self::assertSame([Member::ROLE_USER, 'Ben Test'], [$this->em()->find(Member::class, $ben->getId())?->getRole(), $this->em()->find(Member::class, $ben->getId())?->getName()]);
        $this->client->loginUser($anna);
        $this->ok('POST', '/api/admin/members/'.$ben->getId().'/accounts', ['address' => 'ben@firma.example', 'imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'streng-geheim']);
        $this->ok('POST', '/api/admin/shared', ['address' => 'info@firma.example', 'imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'streng-geheim', 'members' => [$ben->getId()]]);
        foreach (['/api/admin/accounts', '/api/admin/shared', '/api/admin/workspace', '/api/admin/status', '/api/mail/accounts'] as $u) {
            self::assertStringNotContainsString('geheim', (string) json_encode($this->ok('GET', $u)));
        }
        $this->client->loginUser($ben);
        self::assertStringNotContainsString('demo', (string) json_encode($this->ok('GET', '/api/mail/accounts')));
    }

    public function testLeavingHandsOverOnlyWhatWasNotPrivate(): void
    {
        $this->setToday('2027-01-11 10:00');
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($ben);
        foreach ([['Offen', false, ''], ['Vertraulich', true, ''], ['Vertrauliche Reihe', true, 'weekly']] as [$t, $private, $repeat]) {
            $this->ok('POST', '/api/events', ['title' => $t, 'day' => '2027-01-13', 'start' => 600, 'minutes' => 60, 'private' => $private, 'repeat' => $repeat, 'with' => [$clara->getId()]]);
        }
        $note = fn (string $t, array $share) => $this->ok('PUT', '/api/notes/'.$this->ok('POST', '/api/notes', ['title' => $t])['id'].'/share', $share);
        $note('Für alle', ['all' => true]);
        $note('Nur Clara', ['members' => [$clara->getId()]]);
        $this->ok('POST', '/api/notes', ['title' => 'Bens Tagebuch']);

        // Separate session for Anna: Ben's sessions end when he is removed
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($anna);
        self::assertSame(3, $this->ok('GET', '/api/admin/members/'.$ben->getId().'/shared-events')['count']);
        $this->ok('DELETE', '/api/admin/members/'.$ben->getId().'?takeover='.$anna->getId());
        $all = fn (): string => (string) json_encode([$this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-02-08'), $this->ok('GET', '/api/notes'), $this->ok('GET', '/api/search/events?q=vertrau')], JSON_UNESCAPED_UNICODE);
        $a = $all();
        self::assertStringContainsString('Offen', $a);
        self::assertStringContainsString('Für alle', $a);
        foreach (['Vertraulich', 'Nur Clara', 'Tagebuch'] as $x) {
            self::assertStringNotContainsString($x, $a);
        }
        // Clara learns of the cancellations, even if one of the events now formally belongs to her
        $this->client->loginUser($clara);
        $ev = [];
        foreach ($this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-02-08')['events'] as $e) {
            $ev[$e['title']][] = [$e['cancelled'], $e['host'], $e['owner']];
        }
        self::assertSame(['Offen' => [[false, false, $anna->getId()]], 'Vertraulich' => [[true, false, null]], 'Vertrauliche Reihe' => [[true, false, null]]], $ev);
        $notes = array_column($this->ok('GET', '/api/notes'), 'mine', 'title');
        ksort($notes);
        self::assertSame(['Für alle' => false, 'Nur Clara' => true], $notes);
    }

    /** Cancelling a private series reaches each person on their next day; what is already over today is left out */
    public function testCancelledSeriesReachesEveryone(): void
    {
        $this->setToday('2027-01-11 15:00');
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $eva = $this->member('eva');
        $this->client->loginUser($ben);
        $serie = $this->ok('POST', '/api/events', ['title' => 'Vertraulich', 'day' => '2027-01-11', 'start' => 540, 'minutes' => 60, 'private' => true, 'repeat' => 'weekly', 'with' => [$clara->getId(), $eva->getId()]]);
        $a = $this->em()->getRepository(\App\Entity\EventAttendee::class)->findOneBy(['member' => $eva->getId()]) ?? throw new \LogicException();
        $a->decline(new \DateTimeImmutable('2027-01-18'), false);
        $this->em()->flush();
        self::assertNotEmpty($serie);
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($anna);
        self::assertSame(['count' => 0, 'cancelled' => 1], $this->ok('GET', '/api/admin/members/'.$ben->getId().'/shared-events'));
        $this->ok('DELETE', '/api/admin/members/'.$ben->getId().'?takeover='.$anna->getId());
        foreach ([[$anna, []], [$clara, [['2027-01-18', true]]], [$eva, [['2027-01-25', true]]]] as [$who, $want]) {
            $this->client->loginUser($who);
            self::assertSame($want, array_map(static fn (array $e) => [$e['day'], $e['cancelled']], $this->ok('GET', '/api/calendar?from=2027-01-11&to=2027-02-15')['events']), $who->getLogin());
        }
    }

    /** A former admin loses access at once, a new one gains it only after signing in again */
    public function testRoleChangeEndsTheSession(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->member('ben', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $this->ok('PATCH', '/api/admin/members/'.$anna->getId(), ['role' => 'user']);
        $this->api('GET', '/api/admin/workspace');
        self::assertContains($this->httpStatus(), [302, 401, 403]);
    }
}
