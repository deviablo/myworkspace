<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ComposeTest extends WorkspaceTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    private Member $anna;
    private MailAccount $box;

    protected function setUp(): void
    {
        parent::setUp();
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->box = $this->box('anna@example.com', $this->anna);
        $this->client->loginUser($this->anna);
    }

    private function box(string $address, ?Member $owner): MailAccount
    {
        $a = new MailAccount($owner, $owner ? MailAccount::PROTECTED : MailAccount::SHARED, 'Postfach', $address, 'Postfach');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $address);
        $a->setPassword('demo');
        $this->em()->persist($a);
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($a);

        return $a;
    }

    /** @param array<string, mixed> $x */
    private function put(array $x = [], ?MailAccount $a = null): void
    {
        static::getContainer()->get(DemoGateway::class)->put($a ?? $this->box, 'INBOX', $x + ['from' => 'Kunde', 'fromAddr' => 'kunde@x.example', 'to' => [['name' => '', 'addr' => 'anna@example.com']], 'cc' => [], 'subject' => 'Angebot', 'date' => '2027-01-11T09:00:00+01:00', 'seen' => true,
            'messageId' => 'm1@x.example', 'inReplyTo' => '', 'references' => [], 'html' => '<p>Hallo</p>', 'text' => 'Hallo', 'attachments' => []]);
    }

    private function url(string $rest, ?MailAccount $a = null): string { return '/api/mail/'.($a ?? $this->box)->getId().$rest; }

    private function upload(string $name, string $data): string
    {
        $f = tempnam(sys_get_temp_dir(), 'ws');
        file_put_contents($f, $data);
        $this->client->request('POST', '/api/mail/upload', [], ['file' => new UploadedFile($f, $name, null, null, true)], ['HTTP_X_WORKSPACE' => '1']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['id'];
    }

    public function testDraftKeepsEverything(): void
    {
        $this->put();
        $file = $this->upload('Preisliste Übersicht.pdf', '%PDF-1.4 Preise');
        $key = md5('x');
        $d = ['to' => ['Kunde <kunde@x.example>', 'halb getip'], 'cc' => ['"Müller, Jan" <jan@x.example>'], 'bcc' => ['chef@x.example'], 'subject' => 'Re: Angebot',
            'html' => '<p>Guten Tag</p><img alt="" src="data:image/png;base64,'.self::PNG.'"><img data-src="https://x.example/logo.png">', 'attachments' => [$file],
            'inReplyTo' => 'm1@x.example', 'references' => ['m0@x.example', 'm1@x.example'], 'mode' => 'reply', 'thread' => $key, 'uids' => [1]];
        $first = $this->ok('POST', $this->url('/draft'), $d);
        $r = $this->ok('POST', $this->url('/draft'), $d + ['uid' => $first['uid']]);
        $list = $this->ok('GET', $this->url('/list?folder=Drafts'));
        self::assertSame(1, $list['total'], 'the previous draft is replaced');
        self::assertSame(['m0@x.example', 'm1@x.example'], $list['threads'][0]['references']);

        $s = $this->ok('POST', $this->url('/source'), ['folder' => 'Drafts', 'uid' => $r['uid'], 'files' => true]);
        self::assertSame(array_intersect_key($d, $s['draft']), array_replace(array_intersect_key($d, $s['draft']), $s['draft']));
        self::assertSame(8, \count($s['draft']));
        self::assertSame(['Preisliste Übersicht.pdf'], array_column($s['files'], 'name'));
        self::assertStringContainsString('src="data:image/png;base64,'.self::PNG.'"', $s['html']);
        self::assertStringContainsString('data-src="https://x.example/logo.png"', $s['html']);

        // Other programs see the Bcc in the draft too, but it never reaches the recipient
        $m = $this->ok('GET', $this->url('/thread?folder=Drafts&uids='.$r['uid']))['messages'][0];
        self::assertSame([['name' => '', 'addr' => 'chef@x.example']], $m['bcc']);
        $this->ok('POST', $this->url('/send'), ['to' => ['kunde@x.example'], 'bcc' => ['chef@x.example'], 'subject' => 'Re: Angebot', 'html' => $s['html'], 'attachments' => [$s['files'][0]['id']], 'inReplyTo' => 'm1@x.example', 'references' => ['m0@x.example', 'm1@x.example']]);
        $x = static::getContainer()->get(DemoGateway::class)->list($this->box, 'Sent', 1, 5, 'all', '')['items'][0];
        $sent = static::getContainer()->get(DemoGateway::class)->message($this->box, 'Sent', $x['uid'], false) ?? [];
        self::assertSame([], $sent['bcc']);
        self::assertSame('', $sent['draft']);
        self::assertSame(['m0@x.example', 'm1@x.example'], $sent['references']);
        self::assertStringContainsString('src="https://x.example/logo.png"', $sent['html']);
        self::assertStringContainsString('src="cid:', $sent['html']);
        self::assertSame([['Preisliste Übersicht.pdf', false]], array_values(array_map(static fn (array $y) => [$y['name'], $y['inline']], array_filter($sent['attachments'], static fn (array $y) => !$y['inline']))));
        self::assertCount(2, $sent['attachments']);
    }

    public function testDraftFromElsewhereAndEmptyDraft(): void
    {
        $r = $this->ok('POST', $this->url('/draft'), []);
        self::assertSame(['to' => [], 'cc' => [], 'bcc' => [], 'mode' => 'new', 'thread' => '', 'uids' => [], 'inReplyTo' => '', 'references' => []], $this->ok('POST', $this->url('/source'), ['folder' => 'Drafts', 'uid' => $r['uid']])['draft']);
        static::getContainer()->get(DemoGateway::class)->append($this->box, 'Drafts', "From: anna@example.com\r\nTo: Kunde <kunde@x.example>\r\nBcc: chef@x.example\r\nSubject: Vom Handy\r\nIn-Reply-To: <m1@x.example>\r\nReferences: <m1@x.example>\r\nMessage-ID: <h@x>\r\nContent-Type: text/plain\r\n\r\nHallo", true);
        $x = $this->ok('GET', $this->url('/list?folder=Drafts'));
        self::assertCount(2, $x['threads']);
        $uid = array_values(array_filter($x['threads'], static fn (array $t) => 'Vom Handy' === $t['subject']))[0]['uid'];
        $d = $this->ok('POST', $this->url('/source'), ['folder' => 'Drafts', 'uid' => $uid])['draft'];
        self::assertSame(['reply', 'm1@x.example', ['chef@x.example']], [$d['mode'], $d['inReplyTo'], $d['bcc']]);
        self::assertStringContainsString('kunde@x.example', $d['to'][0]);
    }

    public function testQuotedPicturesStayOffNextToHiddenParts(): void
    {
        $this->put(['html' => '<p>Hallo</p><span style="display:none">Vorschau</span><img title="a>b" src="https://spion.example/b.png?u=1">']);
        $html = $this->ok('POST', $this->url('/source'), ['folder' => 'INBOX', 'uid' => 1])['html'];
        self::assertStringContainsString(' data-src="https://spion.example/b.png?u=1"', $html);
        self::assertStringNotContainsString(' src=', $html);
        self::assertStringNotContainsString('Vorschau', $html);
    }

    /** A quote ends up in our own page, not in the isolated frame */
    public function testQuotingAHostileMailIsHarmless(): void
    {
        $this->put(['html' => '<script>alert(1)</script><p onclick="x()" style="background:url(https://spion.example/a.png)">Hallo</p><img src="https://spion.example/b.png" onerror="x()"><img src="cid:logo@x"><img src="cid:svg@x"><iframe src="https://spion.example"></iframe><a href="javascript:x()">Klick</a><form action="https://spion.example"><input name="p"></form>',
            'attachments' => [['name' => 'logo.png', 'mime' => 'image/png', 'cid' => 'logo@x', 'data' => self::PNG], ['name' => 'x.svg', 'mime' => 'image/svg+xml', 'cid' => 'svg@x', 'data' => base64_encode('<svg/>')], ['name' => 'vertrag.pdf', 'mime' => 'application/pdf', 'cid' => 'pdf@x', 'data' => 'eA==']]]);
        $s = $this->ok('POST', $this->url('/source'), ['folder' => 'INBOX', 'uid' => 1, 'files' => true]);
        foreach (['<script', 'onclick', 'onerror', 'url(', '<iframe', 'javascript:', '<form', '<input', 'svg', ' src="http'] as $x) {
            self::assertStringNotContainsString($x, $s['html']);
        }
        self::assertStringContainsString('data-src="https://spion.example/b.png"', $s['html']);
        self::assertStringContainsString('data:image/png;base64,', $s['html']);
        self::assertSame(['vertrag.pdf'], array_column($s['files'], 'name'), 'an attachment with an id stays an attachment');
        self::assertArrayNotHasKey('draft', $s);
        self::assertSame(['vertrag.pdf'], array_values(array_column(array_filter($this->ok('GET', $this->url('/thread?folder=INBOX&uids=1'))['messages'][0]['attachments'], static fn (array $a) => !$a['inline']), 'name')));
    }

    public function testUploadsAreLimitedAndCleanedUp(): void
    {
        $anna = $this->box->getOwner() ?? throw new \LogicException();
        $dir = static::getContainer()->get(\App\Install\InstallState::class)->uploadDir().'/'.$anna->getId();
        array_map(unlink(...), glob($dir.'/*') ?: []);
        $files = static fn () => \count(glob($dir.'/*.json') ?: []);
        $this->put(['attachments' => [['name' => 'vertrag.pdf', 'mime' => 'application/pdf', 'data' => base64_encode('PDF')]]]);
        $id = $this->upload('a.txt', 'Hallo');
        $this->ok('POST', $this->url('/send'), ['to' => ['kunde@x.example'], 'subject' => 'x', 'html' => 'x', 'attachments' => [$id]]);
        self::assertSame(0, $files());
        // Discarded uploads are kept for ten more minutes; using one makes it count as fresh again
        $id = $this->upload('a.txt', 'Hallo');
        $this->ok('DELETE', '/api/mail/upload', ['ids' => [$id, '../../x']]);
        clearstatcache();
        self::assertEqualsWithDelta(time() - 85800, filemtime($dir.'/'.$id), 5);
        $this->ok('POST', $this->url('/draft'), ['subject' => 'x', 'attachments' => [$id]]);
        clearstatcache();
        self::assertEqualsWithDelta(time(), filemtime($dir.'/'.$id), 5);
        // Forwarded several times: the same file, kept until the last window is closed
        $src = fn () => $this->ok('POST', $this->url('/source'), ['folder' => 'INBOX', 'uid' => 1, 'files' => true])['files'][0]['id'];
        [$x, $y] = [$src(), $src()];
        self::assertSame($x, $y);
        $send = fn () => $this->ok('POST', $this->url('/send'), ['to' => ['kunde@x.example'], 'subject' => 'x', 'html' => 'x', 'attachments' => [$x]]);
        $send();
        self::assertSame(2, $files());
        $send();
        self::assertSame(1, $files());
        $x = $src();
        $json = static fn (int $mb) => file_put_contents($dir.'/'.$id.'.json', json_encode(['name' => 'a', 'mime' => '', 'size' => $mb << 20]));
        $json(36);
        foreach (['/send', '/draft'] as $u) {
            $this->refused(413, 'POST', $this->url($u), ['to' => ['kunde@x.example'], 'subject' => 'x', 'html' => 'x', 'attachments' => [$id]], 'höchstens');
        }
        $json(200);
        $f = (string) tempnam(sys_get_temp_dir(), 'ws');
        file_put_contents($f, 'x');
        $this->client->request('POST', '/api/mail/upload', [], ['file' => new UploadedFile($f, 'b.txt', null, null, true)], ['HTTP_X_WORKSPACE' => '1']);
        self::assertSame(413, $this->httpStatus());
        self::assertStringContainsString('200 MB', (string) json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
        $json(1);
        for ($i = 0; $i < 99; ++$i) {
            file_put_contents($dir.'/'.bin2hex(random_bytes(12)).'.json', '{}');
        }
        self::assertSame($x, $src(), 'What is already there works even when the quota is used up');
        array_map(unlink(...), glob($dir.'/'.$x.'*') ?: []);
        file_put_contents($dir.'/'.bin2hex(random_bytes(12)).'.json', '{}');
        $this->refused(413, 'POST', $this->url('/source'), ['folder' => 'INBOX', 'uid' => 1, 'files' => true], '100 Dateien');
        array_map(unlink(...), glob($dir.'/*') ?: []);
        self::assertSame([true, true, false], [\App\Service\Quota::roomFor(1, null), \App\Service\Quota::roomFor(1, 501 << 20), \App\Service\Quota::roomFor(1, 499 << 20)]);
    }

    /** Quoted content sits in the compose window inside the interface and must not cover anything there */
    public function testQuotedStylesCannotLeaveTheirPlace(): void
    {
        $this->put(['html' => '<div style="position:fixed;inset:0;z-index:99;color:red;margin-top:-50px;transform:scale(9);opacity:.1;font-weight:bold">Angebot</div>'
            .'<div style="display:none;max-height:0">Vorschautext <b>versteckt</b></div><span style="font-size:1px;color:transparent">klein</span><span style="font:1px/1 Arial;color:rgba(0,0,0,0)">auch</span><p style="color:rgb(0,0,0);font-size:12px">normal</p>']);
        $s = $this->ok('POST', $this->url('/source'), ['folder' => 'INBOX', 'uid' => 1])['html'];
        self::assertStringContainsString('style="color:red;font-weight:bold"', $s);
        self::assertStringNotContainsString('Vorschautext', $s, 'Hidden content stays out of the reply');
        self::assertStringNotContainsString('versteckt', $s);
        self::assertStringContainsString('<span style="">klein</span><span style="">auch</span><p style="color:rgb(0,0,0);font-size:12px">normal</p>', $s);
    }

    /** The frame is as tall as the mail: sizes relative to the window height would make it grow forever */
    public function testHeightsOfTheWindowAreRemoved(): void
    {
        $this->put(['html' => '<div style="color:red;height:200vh">A</div><p style="min-height:calc(1dvh + 2px);width:50vw">B</p>']);
        $this->client->request('GET', $this->url('/body?folder=INBOX&uid=1'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('color:red', $html);
        self::assertStringContainsString('width:50vw', $html);
        self::assertStringNotContainsString('vh', $html);
    }

    /** Styles can load content in disguise: to the browser, \75rl(…) means url(…) */
    public function testDisguisedAddressesInStylesAreRemoved(): void
    {
        $big = base64_encode(random_bytes(1_300_000));
        $this->put(['html' => '<p style="color:red;background:\\75rl(/logout)">A</p><p style="background:image-set(&quot;/logout&quot; 1x)">B</p><ul style="list-style-image:url(/logout)"><li>C</li></ul><img src="data:image/png;base64,'.$big.'">']);
        $this->client->request('GET', $this->url('/body?folder=INBOX&uid=1&images=1'));
        $r = $this->client->getResponse();
        foreach ([(string) $r->getContent(), $this->ok('POST', $this->url('/source'), ['folder' => 'INBOX', 'uid' => 1])['html']] as $html) {
            self::assertStringNotContainsString('logout', $html);
            self::assertStringContainsString('color:red', $html);
            self::assertStringContainsString('base64,'.$big, $html, 'a large picture does not empty the email');
        }
        self::assertStringContainsString('img-src data:', (string) $r->headers->get('Content-Security-Policy'));
        $this->client->request('GET', '/logout');
        self::assertSame(405, $this->client->getResponse()->getStatusCode());
        $this->ok('GET', '/api/mail/accounts');
    }

    public function testDeepQuotingIsCheap(): void
    {
        $this->put(['html' => '', 'text' => 'Hallo'.\PHP_EOL.str_repeat('>', 20000).' tief']);
        $t = microtime(true);
        $this->client->request('GET', $this->url('/body?folder=INBOX&uid=1'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('tief', (string) $this->client->getResponse()->getContent());
        self::assertLessThan(1.5, microtime(true) - $t);
    }

    public function testNothingWithoutLogin(): void
    {
        $this->client->getCookieJar()->clear();
        foreach ([['GET', $this->url('/find?message=x')], ['POST', $this->url('/links')], ['POST', $this->url('/source')], ['GET', '/api/mail/accounts'], ['GET', '/api/mail/detect?address=a@b.de'], ['POST', '/api/mail/upload'], ['GET', '/api/mail/trust'], ['POST', '/api/mail/trust'], ['DELETE', '/api/mail/trust/1'], ['GET', '/api/contacts/all'], ['GET', '/api/contacts/find?address=x'], ['GET', '/api/contacts/suggest?q=a'], ['GET', '/api/contacts/history?address=x']] as [$m, $u]) {
            $this->api($m, $u, 'GET' === $m ? null : []);
            self::assertSame(302, $this->httpStatus(), "$m $u");
        }
    }

    public function testTrustedSendersArePersonal(): void
    {
        $this->ok('POST', '/api/mail/trust', ['address' => 'kunde@x.example']);
        $id = $this->ok('GET', '/api/mail/trust')[0]['id'];
        $this->client->loginUser($this->member('ben'));
        self::assertSame([], $this->ok('GET', '/api/mail/trust'));
        $this->api('DELETE', '/api/mail/trust/'.$id);
        $this->client->loginUser($this->anna);
        self::assertCount(1, $this->ok('GET', '/api/mail/trust'));
    }

    public function testAnswersToOddMessageIds(): void
    {
        $this->ok('POST', $this->url('/send'), ['to' => ['kunde@x.example'], 'subject' => 'Re: x', 'html' => 'x', 'inReplyTo' => "ohne klammer\r\nBcc: dieb@x.example", 'references' => ['a b@@c']]);
        $m = static::getContainer()->get(DemoGateway::class)->list($this->box, 'Sent', 1, 5, 'all', '')['items'][0];
        self::assertSame(['ab@@c', 'ohneklammerBcc:dieb@x.example'], $m['references']);
    }

    public function testMissingAttachmentStopsSending(): void
    {
        $this->api('POST', $this->url('/send'), ['to' => ['kunde@x.example'], 'subject' => 'x', 'html' => 'x', 'attachments' => [str_repeat('a', 24)]]);
        self::assertSame(409, $this->httpStatus());
        self::assertSame(0, $this->ok('GET', $this->url('/list?folder=Sent'))['total']);
        $mine = $this->upload('geheim.txt', 'geheim');
        $ben = $this->member('ben');
        $his = $this->box('ben@example.com', $ben);
        $this->client->loginUser($ben);
        $this->api('POST', $this->url('/draft', $his), ['attachments' => [$mine]]);
        self::assertSame(409, $this->httpStatus());
    }

    /** Linked by Message-ID: the mail may move, and everyone sees only what they can see anyway */
    public function testTasksAndEventsFromAMail(): void
    {
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $box = $this->box('info@example.com', null);
        $access = new SharedAccess($box, $ben);
        $this->em()->persist($access);
        $this->em()->persist(new SharedAccess($box, $this->anna));
        $this->em()->flush();
        $this->put(['subject' => 'Logo'], $box);
        $from = ['fromMail' => ['account' => $box->getId(), 'message' => 'm1@x.example']];
        $this->ok('POST', '/api/tasks', ['title' => 'Logo entwerfen', 'minutes' => 60, 'team' => true, 'newProject' => 'Allgemein'] + $from);
        $this->ok('POST', '/api/tasks', ['title' => 'Nur für mich', 'minutes' => 15] + $from);
        $this->ok('POST', '/api/events', ['title' => 'Gespräch', 'day' => '2030-01-15', 'start' => 600, 'minutes' => 60] + $from);
        $links = function (string $where) use ($box): array {
            $l = 'thread' === $where ? $this->ok('GET', $this->url('/thread?folder=INBOX&uids=1', $box))['links'] : $this->ok('POST', $this->url('/links', $box), ['messages' => ['m1@x.example', '', 7]]);

            return [array_column($l['tasks'], 'title'), array_column($l['events'], 'title')];
        };
        self::assertSame([['Logo entwerfen', 'Nur für mich'], ['Gespräch']], $links('thread'));
        $this->client->loginUser($ben);
        self::assertSame([['Logo entwerfen'], []], $links('thread'));
        self::assertSame([['Logo entwerfen'], []], $links('links'));
        $task = fn (): array => array_values(array_filter($this->ok('GET', '/api/tasks')['team'], static fn (array $t) => 'Logo entwerfen' === $t['title']))[0];
        self::assertSame(['account' => $box->getId(), 'message' => 'm1@x.example'], $task()['origin']);
        $find = $this->url('/find?message='.rawurlencode('m1@x.example'), $box);
        $this->ok('POST', $this->url('/action', $box), ['folder' => 'INBOX', 'uids' => [1], 'action' => 'archive']);
        $x = $this->ok('GET', $find);
        self::assertSame(['Archive', 'Logo', $box->getId()], [$x['folder'], $x['subject'], $x['acct']]);
        $this->api('GET', $this->url('/find?message=fremd', $box));
        self::assertSame(404, $this->httpStatus());
        $gone = function () use ($task, $find, $box): void {
            self::assertNull($task()['origin']);
            foreach ([['GET', $find, null], ['POST', $this->url('/links', $box), ['messages' => ['m1@x.example']]]] as [$m, $u, $b]) {
                $this->api($m, $u, $b);
                self::assertSame(404, $this->httpStatus());
            }
        };
        $this->em()->remove($this->em()->find(SharedAccess::class, $access->getId()) ?? throw new \LogicException());
        $this->em()->flush();
        $gone();
        $this->client->loginUser($clara);
        $gone();
    }

    public function testStrangersAndRevokedAccess(): void
    {
        $this->put();
        $draft = $this->ok('POST', $this->url('/draft'), ['subject' => 'Geheim'])['uid'];
        $ben = $this->member('ben');
        $shared = $this->box('info@example.com', null);
        $access = new SharedAccess($shared, $ben);
        $this->em()->persist($access);
        $this->em()->flush();
        $this->put([], $shared);
        $try = function (MailAccount $a) use ($draft): array {
            $out = [];
            foreach ([['POST', '/source', ['folder' => 'INBOX', 'uid' => 1]], ['POST', '/draft', ['subject' => 'x']], ['DELETE', '/draft?uid='.$draft, null], ['POST', '/send', ['to' => ['k@x.example'], 'html' => 'x']], ['GET', '/search?q=hallo', null]] as [$m, $u, $b]) {
                $this->api($m, $this->url($u, $a), $b);
                $out[] = $this->httpStatus();
            }

            return array_values(array_unique($out));
        };
        self::assertSame([404], $try($shared), 'admin without access');
        $this->client->loginUser($ben);
        self::assertSame([404], $try($this->box), 'someone else\'s mailbox');
        self::assertSame([200], $try($shared));
        $this->em()->remove($this->em()->find(SharedAccess::class, $access->getId()) ?? throw new \LogicException());
        $this->em()->flush();
        self::assertSame([404], $try($shared), 'after losing access');
        $this->client->loginUser($this->anna);
        self::assertSame(1, $this->ok('GET', $this->url('/list?folder=Drafts'))['total']);
    }
}
