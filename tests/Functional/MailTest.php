<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Mail\DemoGateway;

final class MailTest extends WorkspaceTestCase
{
    private function account(?Member $owner, string $kind = MailAccount::PROTECTED, string $addr = 'anna@firma.example'): MailAccount
    {
        $a = new MailAccount($owner, $kind, 'Büro', $addr, 'Anna');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
        $em = $this->em();
        $em->persist($a);
        $em->flush();
        /** @var DemoGateway $g */
        $g = static::getContainer()->get(DemoGateway::class);
        $g->reset($a);

        return $a;
    }

    private function put(MailAccount $a, string $subject, string $html, string $from = 'kunde@example.de', array $x = []): void
    {
        static::getContainer()->get(DemoGateway::class)->put($a, $x['folder'] ?? 'INBOX', ['from' => 'Kunde', 'fromAddr' => $from, 'to' => [], 'cc' => [], 'subject' => $subject, 'date' => $x['date'] ?? date(DATE_ATOM),
            'seen' => false, 'messageId' => bin2hex(random_bytes(4)).'@example.de', 'inReplyTo' => '', 'references' => [], 'html' => $html, 'text' => strip_tags($html), 'attachments' => []]);
    }

    public function testAccountsAreStrictlySeparated(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $a = $this->account($anna);
        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/mail/accounts'));
        $this->api('GET', '/api/mail/'.$a->getId().'/list');
        self::assertSame(404, $this->httpStatus());
        $this->client->loginUser($anna);
        self::assertCount(1, $this->api('GET', '/api/mail/accounts'));
    }

    public function testThreadsAndSanitizing(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $this->put($a, 'Angebot', '<p>Hallo<script>alert(1)</script><img src="https://tracker.example/p.gif"></p>', x: ['date' => '2026-11-01T10:00:00+01:00']);
        $this->put($a, 'Re: Angebot', '<p>Noch eine Frage</p>', x: ['date' => '2026-11-02T10:00:00+01:00']);
        $this->client->loginUser($anna);
        $r = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=INBOX');
        self::assertCount(1, $r['threads']);
        self::assertSame(2, $r['threads'][0]['count']);
        $t = $this->api('GET', '/api/mail/'.$a->getId().'/thread?folder=INBOX&uids='.implode(',', $r['threads'][0]['uids']));
        self::assertCount(2, $t['messages']);
        $body = function () use ($a, $t): string {
            $this->client->request('GET', '/api/mail/'.$a->getId().'/body?folder=INBOX&uid='.$t['messages'][0]['uid']);

            return (string) $this->client->getResponse()->getContent();
        };
        self::assertStringNotContainsString('script', (string) strstr($body(), '<body>'));
        self::assertStringNotContainsString('tracker.example', $body());
        self::assertSame(1, $t['blocked']);
        $this->api('POST', '/api/mail/trust', ['address' => 'kunde@example.de']);
        $t = $this->api('GET', '/api/mail/'.$a->getId().'/thread?folder=INBOX&uids='.implode(',', $r['threads'][0]['uids']));
        self::assertSame(0, $t['blocked']);
        self::assertStringContainsString('tracker.example', $body());
    }

    /** Someone who merely uses a known sender's name gets neither their image permission nor their avatar */
    public function testUnconfirmedSendersGetNoTrust(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        static::getContainer()->get(DemoGateway::class)->put($a, 'INBOX', ['from' => 'Kunde', 'fromAddr' => 'kunde@example.de', 'to' => [], 'cc' => [], 'subject' => 'Hallo', 'date' => date(DATE_ATOM), 'seen' => false, 'messageId' => 'm@x', 'html' => '<img src="https://tracker.example/p.gif">', 'text' => '', 'attachments' => [], 'real' => false]);
        $this->client->loginUser($anna);
        $this->api('POST', '/api/mail/trust', ['address' => 'kunde@example.de']);
        $t = $this->ok('GET', '/api/mail/'.$a->getId().'/thread?folder=INBOX&uids=1');
        self::assertSame([1, false, true, false, false], [$t['blocked'], $t['trusted'], $t['unsure'], $t['messages'][0]['real'], $t['messages'][0]['own']]);
        $this->client->request('GET', '/api/mail/'.$a->getId().'/body?folder=INBOX&uid=1');
        self::assertStringNotContainsString('tracker.example', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/api/mail/'.$a->getId().'/body?folder=INBOX&uid=1&images=1');
        self::assertStringContainsString('tracker.example', (string) $this->client->getResponse()->getContent(), 'Loading once always works');
    }

    public function testHostileMailStaysHarmless(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $svg = ['name' => 'bild.svg', 'mime' => 'image/svg+xml', 'data' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'cid' => 'x1'];
        $png = ['name' => 'bild.png', 'mime' => 'image/png', 'data' => base64_encode('PNG'), 'cid' => 'x2'];
        $web = ['name' => 'seite.html', 'mime' => 'text/html', 'data' => base64_encode('<script>alert(1)</script>')];
        static::getContainer()->get(DemoGateway::class)->put($a, 'INBOX', ['from' => 'Böse', 'fromAddr' => 'x@evil.example', 'to' => [], 'cc' => [], 'subject' => 'Hallo', 'date' => date(DATE_ATOM), 'seen' => false, 'messageId' => 'm1@evil', 'inReplyTo' => '', 'references' => [],
            'html' => '<img src="https://evil.example/pixel.png"><img src="cid:x2"><img src="cid:x1" srcset="https://evil.example/s.png 2x"><img src=x onerror=alert(1)><table background="https://evil.example/b.png"><tr><td style="background:url(https://evil.example/c.png)">A</td></tr></table>'
                .'<a href="javascript:alert(1)">Klick</a><form action="https://evil.example"><input name="pw"></form><iframe src="https://evil.example"></iframe><link rel="stylesheet" href="https://evil.example/x.css"><meta http-equiv="refresh" content="0;url=https://evil.example">',
            'text' => 'A', 'attachments' => [$svg, $png, $web]]);
        $this->client->loginUser($anna);
        $base = '/api/mail/'.$a->getId();
        $this->client->request('GET', $base.'/body?folder=INBOX&uid=1');
        $page = (string) $this->client->getResponse()->getContent();
        foreach (['evil.example', 'onerror', 'javascript:', '<form', '<input', '<iframe', '<link'] as $bad) {
            self::assertStringNotContainsString($bad, $page, $bad);
        }
        self::assertStringContainsString('src="data:image/png;base64,'.base64_encode('PNG').'"', $page, 'Embedded pictures come along instead of fetching the email again for each');
        self::assertStringNotContainsString('svg', $page, 'An SVG can contain code');
        self::assertStringNotContainsString('cid', $page);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $csp = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');
        self::assertStringContainsString("default-src 'none'; img-src data: ;", $csp);
        self::assertStringNotContainsString('script-src', $csp);
        $this->refused(422, 'POST', $base.'/folders', ['action' => 'create', 'name' => "Neu\rA1 DELETE INBOX"], 'in einer Zeile');
        $this->client->request('GET', $base.'/attachment?folder=INBOX&uid=1&index=2&view=1');
        $h = $this->client->getResponse()->headers;
        self::assertStringStartsWith('attachment', (string) $h->get('Content-Disposition'));
        self::assertStringContainsString('sandbox', (string) $h->get('Content-Security-Policy'));
        self::assertSame('nosniff', $h->get('X-Content-Type-Options'));
    }

    public function testSendAndMove(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $this->put($a, 'Hallo', 'Text');
        $this->client->loginUser($anna);
        $r = $this->api('POST', '/api/mail/'.$a->getId().'/send', ['to' => ['kunde@example.de'], 'subject' => 'Test', 'html' => '<p>Hallo</p>']);
        self::assertTrue($r['sent']);
        $this->api('POST', '/api/mail/'.$a->getId().'/send', ['to' => ['kein-adresse'], 'subject' => 'x', 'html' => '']);
        self::assertSame(422, $this->httpStatus());
        $sent = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=Sent');
        self::assertSame('Test', $sent['threads'][0]['subject']);
        $in = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=INBOX');
        $this->api('POST', '/api/mail/'.$a->getId().'/action', ['folder' => 'INBOX', 'uids' => $in['threads'][0]['uids'], 'action' => 'archive']);
        self::assertSame(0, $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=INBOX')['total']);
        self::assertSame(1, $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=Archive')['total']);
    }

    public function testAdminSetsUpAccounts(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $demo = ['imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x'];

        $this->client->loginUser($ben);
        $this->api('POST', '/api/admin/shared', ['address' => 'info@firma.example', 'members' => [$ben->getId()]] + $demo);
        self::assertSame(403, $this->httpStatus());

        $this->client->loginUser($anna);
        $shared = $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'displayName' => 'Firma', 'members' => [$ben->getId()], 'login' => ''] + $demo);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('demo', $shared['server']['imapHost']);
        self::assertSame('info@firma.example', $shared['server']['login']);
        // The stored password never goes to a different server
        $server = ['imapHost' => 'demo', 'imapPort' => 143, 'imapSecurity' => 'starttls', 'smtpHost' => 'demo', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'login' => 'info'];
        $this->refused(422, 'PATCH', '/api/admin/shared/'.$shared['id'], $server, 'Passwort');
        $this->em()->clear();
        $shared = $this->api('PATCH', '/api/admin/shared/'.$shared['id'], $server + ['password' => 'geheim']);
        self::assertSame([143, 'starttls', 587, 'info'], [$shared['server']['imapPort'], $shared['server']['imapSecurity'], $shared['server']['smtpPort'], $shared['server']['login']]);
        $box = $this->api('POST', '/api/admin/members/'.$ben->getId().'/accounts', ['name' => 'Büro', 'address' => 'ben@firma.example'] + $demo);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('demo', $box['server']['imapHost']);
        self::assertSame(['ben@firma.example'], array_column($this->api('GET', '/api/admin/accounts'), 'address'));
        $box = $this->api('PATCH', '/api/admin/members/'.$ben->getId().'/accounts/'.$box['id'], ['name' => 'Kanzlei']);
        self::assertSame('Kanzlei', $box['name']);
        self::assertSame([], $this->api('GET', '/api/mail/accounts'));

        $this->client->loginUser($ben);
        $acc = $this->api('GET', '/api/mail/accounts');
        self::assertSame(['Kanzlei', 'Info'], array_column($acc, 'name'));
        self::assertArrayNotHasKey('server', $acc[0]);
        $this->api('POST', '/api/mail/accounts', ['address' => 'ben@privat.example'] + $demo);
        self::assertContains($this->httpStatus(), [404, 405]);
        $this->api('PATCH', '/api/mail/accounts/'.$acc[0]['id'], ['name' => 'Anders']);
        self::assertContains($this->httpStatus(), [404, 405]);
        $this->api('DELETE', '/api/mail/accounts/'.$acc[0]['id']);
        self::assertContains($this->httpStatus(), [404, 405]);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId().'/accounts/'.$acc[0]['id']);
        self::assertSame(403, $this->httpStatus());
        self::assertCount(2, $this->api('GET', '/api/mail/accounts'));

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId().'/accounts/'.$acc[0]['id']);
        self::assertSame(200, $this->httpStatus());
        $this->client->loginUser($ben);
        self::assertSame(['Info'], array_column($this->api('GET', '/api/mail/accounts'), 'name'));
    }

    public function testSearchInMailbox(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $this->put($a, 'Rechnung fehlt', 'Bitte Rechnung schicken');
        $this->client->loginUser($anna);
        $this->put($a, 'Rechnung Spam', 'x', x: ['folder' => 'Junk']);
        $this->put($a, 'Alte Rechnung', 'x', x: ['folder' => 'Archive']);
        $r = $this->ok('GET', '/api/mail/'.$a->getId().'/search?q=rechnung');
        self::assertSame([['Rechnung fehlt', 'INBOX', $a->getId()], ['Alte Rechnung', 'Archive', $a->getId()]], array_map(static fn (array $t) => [$t['subject'], $t['folder'], $t['acct']], $r['threads']));
        self::assertSame(['threads' => [], 'more' => false], $this->ok('GET', '/api/mail/'.$a->getId().'/search?q=x'));
    }

    public function testInternalMailServersAreRejected(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->member('ben');
        $this->client->loginUser($anna);
        foreach ([['127.0.0.1', 'smtp.example.org'], ['demo', '10.0.0.5'], ['192.168.178.1', '192.168.178.1']] as [$imap, $smtp]) {
            $r = $this->api('POST', '/api/admin/members/'.$anna->getId().'/accounts', ['address' => 'anna@firma.example', 'password' => 'x', 'imapHost' => $imap, 'smtpHost' => $smtp]);
            self::assertSame(422, $this->httpStatus(), $imap.' / '.$smtp);
            self::assertStringContainsString('internen Netz', $r['error']);
        }
        foreach ([[['imapSecurity' => 'none'], 'Ohne Verschlüsselung'], [['imapPort' => 22], 'Port ist nicht erlaubt'], [['smtpPort' => 6379], 'Port ist nicht erlaubt']] as [$x, $say]) {
            $this->refused(422, 'POST', '/api/admin/members/'.$anna->getId().'/accounts', $x + ['address' => 'anna@firma.example', 'password' => 'x', 'imapHost' => '93.184.216.34', 'smtpHost' => '93.184.216.34'], $say);
        }
        $this->api('POST', '/api/admin/shared', ['address' => 'info@firma.example', 'password' => 'x', 'imapHost' => '172.16.0.9', 'smtpHost' => '172.16.0.9', 'members' => []]);
        self::assertSame(422, $this->httpStatus());
        self::assertSame([], $this->api('GET', '/api/mail/accounts'));
    }
}
