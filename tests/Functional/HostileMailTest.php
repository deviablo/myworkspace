<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Mail\MailHistory;
use App\Mail\MailService;
use App\Mail\RawMail;
use App\Mail\TooBig;
use App\Tests\Support\ImapServer;

/** Mails meant to cripple the workspace: the inbox stays readable and each of them can be deleted. */
final class HostileMailTest extends WorkspaceTestCase
{
    private ?ImapServer $server = null;
    private MailAccount $a;

    protected function setUp(): void
    {
        $_ENV['WORKSPACE_ALLOW_INTERNAL_MAIL'] = '1';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset($_ENV['WORKSPACE_ALLOW_INTERNAL_MAIL']);
        $this->server = null;
        parent::tearDown();
    }

    /** @param list<string> $mails */
    private function box(array $mails): string
    {
        $this->server = new ImapServer($mails);
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->a = new MailAccount($anna, MailAccount::PROTECTED, 'Büro', 'anna@firma.example', 'Anna');
        $this->a->setServer('127.0.0.1', $this->server->port, 'none', '127.0.0.1', 25, 'none', 'anna');
        $this->a->setPassword('geheim');
        $this->em()->persist($this->a);
        $this->em()->flush();
        $this->client->loginUser($anna);

        return '/api/mail/'.$this->a->getId();
    }

    /** The small server handles one connection at a time, so the previous one must be closed */
    protected function api(string $method, string $url, ?array $body = null, bool $header = true): array
    {
        gc_collect_cycles();

        return parent::api($method, $url, $body, $header);
    }

    private static function nested(int $deep): string
    {
        $s = "From: x@evil.example\r\nSubject: Tief\r\nContent-Type: multipart/mixed; boundary=b0x\r\n\r\n";
        for ($i = 1; $i < $deep; ++$i) {
            $s .= '--b'.($i - 1)."x\r\nContent-Type: multipart/mixed; boundary=b{$i}x\r\n\r\n";
        }

        $s .= '--b'.($deep - 1)."x\r\n\r\nHallo\r\n";
        for ($i = $deep - 1; $i >= 0; --$i) {
            $s .= "--b{$i}x--\r\n\r\n";
        }

        return $s;
    }

    private function body(string $base, int $uid, string $x = ''): string
    {
        gc_collect_cycles();
        $this->client->request('GET', "$base/body?folder=INBOX&uid=$uid$x");
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    public function testMalformedMailsStayReadable(): void
    {
        $base = $this->box([
            "From: a@x.example\r\nSubject: Datum\r\nDate: gestern oder so\r\n\r\nHallo 1",
            "From: a@x.example\r\nSubject: Doppelt\r\nDate: Mon, 11 Jan 2027 09:00:00 +0100\r\nDate: Mon, 11 Jan 2027 09:00:00 +0100\r\nDate: x\r\n\r\nHallo 2",
            "From: a@x.example\r\nSubject: Verweise\r\nReferences: <1@x>\r\nReferences: <2@x>\r\nReferences: <3@x>\r\nMessage-ID: <v@x>\r\n\r\nHallo 3",
            "From: \"J\xf6rg\" <j\xf6rg@x.example>\r\nSubject: Gr\xfc\xdfe\r\nMessage-ID: <\xe4@x>\r\nContent-Type: multipart/mixed; boundary=X\r\n\r\n--X\r\nDate: Quatsch\r\nDate: Quatsch\r\nDate: Quatsch\r\nReferences: a\r\nReferences: b\r\nReferences: c\r\nContent-Type: text/plain; charset=iso-8859-1\r\n\r\nSch\xf6n\r\n--X\r\nContent-Type: application/pdf; name=\"\xfc.pdf\"\r\nContent-Disposition: attachment; filename=\"\xfc.pdf\"\r\n\r\nPDF\r\n--X--\r\n",
            '',
            "From: ".str_repeat('a@b, ', 20000)."\r\nSubject: ".str_repeat('=?', 20000)."\r\n\r\nHallo 6",
        ]);
        $l = $this->ok('GET', $base.'/list?folder=INBOX');
        self::assertSame(6, $l['total']);
        self::assertCount(6, array_merge(...array_column($l['threads'], 'uids')));
        $by = array_column($l['threads'], null, 'uid');
        self::assertStringStartsWith('2027-01-10T08:00', $by[1]['date'], 'Without a usable date the time of arrival counts');
        self::assertStringStartsWith('2027-01-11T09:00', $by[2]['date']);
        self::assertSame(['1@x'], $by[3]['references']);
        self::assertSame(['Jörg', 'Grüße', 'ä@x'], [$by[4]['from'], $by[4]['subject'], $by[4]['messageId']]);
        self::assertCount(1, $this->ok('GET', $base.'/search?q=Verweise')['threads']);
        foreach ([1 => 'Hallo 1', 2 => 'Hallo 2', 3 => 'Hallo 3', 4 => 'Schön', 5 => '', 6 => 'Hallo 6'] as $uid => $text) {
            $t = $this->ok('GET', "$base/thread?folder=INBOX&uids=$uid");
            self::assertSame($uid, $t['messages'][0]['uid']);
            self::assertStringContainsString($text, $this->body($base, $uid));
        }
        self::assertSame(['ü.pdf'], array_column($this->ok('GET', $base.'/thread?folder=INBOX&uids=4')['messages'][0]['attachments'], 'name'));
        $this->ok('POST', $base.'/action', ['folder' => 'INBOX', 'uids' => [5], 'action' => 'delete']);
    }

    public function testNestedAndHugeMailsAreNotOpened(): void
    {
        $base = $this->box([self::nested(5000), "From: x@evil.example\r\nSubject: Teile\r\nContent-Type: multipart/mixed; boundary=a\r\n\r\n".str_repeat("--a\r\n\r\nx\r\n", 600), "From: a@x.example\r\nSubject: Normal\r\n\r\nHallo"]);
        self::assertCount(3, $this->ok('GET', $base.'/list?folder=INBOX')['threads']);
        foreach ([1, 2] as $uid) {
            self::assertStringContainsString('zu groß, um sie hier anzuzeigen', $this->body($base, $uid));
            self::assertSame('mail.big', $this->ok('GET', "$base/thread?folder=INBOX&uids=$uid")['messages'][0]['problem']);
            $this->refused(409, 'POST', $base.'/source', ['folder' => 'INBOX', 'uid' => $uid], 'zu groß');
        }
        self::assertStringContainsString('Hallo', $this->body($base, 3));
        self::assertSame('Hallo', trim((new RawMail(self::nested(20)))->parse()['text']), 'This depth is still fine');
        $this->expectException(TooBig::class);
        (new RawMail(self::nested(31)))->parse();
    }

    /** Subject after 100 KB of other headers, and mixed line endings */
    public function testLongAndMixedHeaders(): void
    {
        $base = $this->box([str_repeat("X-Spam: ".str_repeat('x', 90)."\r\n", 1000)."From: a@x.example\r\nSubject: Weit unten\r\nContent-Type: text/html\r\n\r\n<b>Hallo</b>", "From: b@x.example\nSubject: Gemischt\nContent-Type: text/html\n\n<i>Hallo</i>\r\nEnde\n"]);
        self::assertEqualsCanonicalizing(['Weit unten', 'Gemischt'], array_column($this->ok('GET', $base.'/list?folder=INBOX')['threads'], 'subject'));
        self::assertStringContainsString('<b>Hallo</b>', $this->body($base, 1));
        self::assertStringContainsString('<i>Hallo</i>', $this->body($base, 2));
    }

    /** Whatever the workspace opens must fit, because running out of memory cannot be caught */
    public function testMemoryIsEnoughForWhatIsOpened(): void
    {
        $mail = static fn (int $size) => "From: a@x.example\r\nContent-Type: multipart/mixed; boundary=X\r\n\r\n--X\r\nContent-Type: text/plain\r\n\r\nHallo\r\n--X\r\nContent-Type: application/pdf; name=a.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(str_repeat('QUJD', intdiv($size, 4)), 76, "\r\n")."\r\n--X--\r\n";
        $this->server = new ImapServer([$mail(7_000_000), $mail(30_000_000), self::nested(5000)]);
        $got = [];
        foreach ([1, 2, 3] as $uid) {
            exec(implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, '-d', 'memory_limit=128M', __DIR__.'/../Support/read-mail.php', (string) $this->server->port, (string) $uid])), $got);
        }
        self::assertSame(['ok 1', 'mail.big 0', 'mail.big 0'], $got);
    }

    public function testTangledHtmlIsShortenedQuickly(): void
    {
        $s = static::getContainer()->get(MailService::class);
        $w = ['one' => '', 'many' => '', 'less' => '', 'signature' => ''];
        $start = microtime(true);
        foreach ([str_repeat('<div>', 300000).'Text', str_repeat('<blockquote>', 100000).'Text', str_repeat('<p>a</p>', 200000).'Text'] as $html) {
            $r = $s->sanitize($html, false, [], true);
            self::assertTrue($r['cut']);
            self::assertStringContainsString('a' === $html[3] ? 'a' : 'Text', $r['html']);
        }
        $r = $s->sanitize(str_repeat('<div>', 900).'Text', false, [], true);
        self::assertFalse($r['cut']);
        self::assertStringContainsString('Text', MailHistory::html($r['html'], $w));
        self::assertLessThan(5, microtime(true) - $start);
    }

    /** Only the interface itself marks as read, never an image in a mail that points to our own URL */
    public function testPicturesCannotTriggerAnything(): void
    {
        $base = $this->box(["From: a@x.example\r\nSubject: Eins\r\n\r\nHallo"]);
        foreach (['/thread?folder=INBOX&uids=1', '/list?folder=INBOX', '/search?q=Eins', '/folders', '/find?message=x'] as $path) {
            $this->api('GET', $base.$path, header: false);
            self::assertSame(403, $this->httpStatus(), $path);
        }
        $this->body($base, 1);
        self::assertFalse($this->ok('GET', $base.'/list?folder=INBOX')['threads'][0]['seen']);
        $this->ok('GET', $base.'/thread?folder=INBOX&uids=1');
        self::assertTrue($this->ok('GET', $base.'/list?folder=INBOX')['threads'][0]['seen']);
    }

    public function testOnlyPicturesMayLoad(): void
    {
        $html = static::getContainer()->get(MailService::class)->sanitize('<picture><source srcset="https://evil.example/1"><img src="https://evil.example/2"></picture><video poster="/api/mail/1/list" src="https://evil.example/3"></video><audio src="https://evil.example/4"></audio><map><area href="https://evil.example/5"></map><a href="https://ok.example" ping="https://evil.example/6">x</a><img lowsrc="https://evil.example/7" usemap="#m" src="cid:a">', false, []);
        self::assertStringNotContainsString('evil.example', $html['html']);
        self::assertStringNotContainsString('/api/mail', $html['html']);
        self::assertSame(1, $html['blocked'], 'The picture inside <picture> stays one');
    }
}
