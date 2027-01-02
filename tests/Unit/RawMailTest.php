<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Mail\Mime;
use App\Mail\RawMail;
use PHPUnit\Framework\TestCase;

final class RawMailTest extends TestCase
{
    private static function of(string $head): RawMail { return new RawMail(str_replace("\n", "\r\n", $head)."\r\n\r\nHallo"); }

    private static function mail(string $s): RawMail { return new RawMail(str_replace("\n", "\r\n", $s)); }

    public function testNamesCannotPretendToBeAnotherAddress(): void
    {
        $from = static fn (string $s) => self::of('From: '.$s)->summary(1, true)['from'];
        self::assertSame(['x@evil.example', 'x@evil.example', 'x@evil.example', 'Chefin', 'Müller, Jörg'], [
            $from('"chefin@firma.example" <x@evil.example>'), $from('Chefin (chefin＠firma.example) <x@evil.example>'), $from('=?utf-8?Q?chefin=40firma.example?= <x@evil.example>'),
            $from('Chefin <chefin@firma.example>'), $from('=?utf-8?Q?M=C3?= =?utf-8?Q?=BCller=2C_J=C3=B6rg?= <x@evil.example>'),
        ]);
        self::assertSame('Anna exe.gpj', Mime::clean("Anna \u{202E}exe.gpj\u{202C}"));
        self::assertSame('Rechnungfdp.exe', self::of("Subject: Rechnung\u{202E}fdp.exe")->summary(1, true)['subject']);
    }

    public function testOnlyTheOwnProviderConfirmsASender(): void
    {
        $ar = 'Authentication-Results: mx.anbieter.example; ';
        $real = static fn (string $head, string $host = 'imap.anbieter.example', string $from = 'From: Chefin <chefin@firma.example>') => self::of($head."\n".$from)->isReal($host);
        foreach ([
            $ar.'spf=pass smtp.mailfrom=x@y; dmarc=pass (p=reject (streng)) header.from=firma.example',
            "Authentication-Results: mx.anbieter.example 1;\n dkim=pass header.d=firma.example header.s=s1",
            $ar.'dkim=pass header.i="x@y"@evil.example; dkim/1=pass header.i=@firma.example',
            "Authentication-Results: mx.anbieter.example; bimi=skipped\nAuthentication-Results: mx.anbieter.example; dmarc=pass header.from=firma.example",
        ] as $head) {
            self::assertTrue($real($head), $head);
        }
        foreach ([
            'X: y',
            'Authentication-Results: mx.evil.example; dmarc=pass header.from=firma.example',
            $ar.'dmarc=fail header.from=firma.example; dkim=pass header.d=firma.example',
            $ar.'dmarc=none; dkim=pass header.d=firma.example',
            $ar.'dmarc=pass',
            $ar.'dmarc=pass header.from=evil.example; dkim=pass header.d=firma.example',
            $ar.'dkim=pass header.i=firma.example',
            $ar.'dkim=pass header.i=@firma.example@evil.example',
            $ar.'dkim=pass header.i=firma.example/@evil.example',
            $ar.'spf=pass smtp.mailfrom=";dmarc=pass header.from=firma.example;"@evil.example',
            $ar.'spf=pass (x; (y) dmarc=pass header.from=firma.example)',
            $ar.'spf=pass (x; dmarc=pass header.from=firma.example',
            $ar.'spf=pass x); dmarc=pass header.from=firma.example',
            $ar.'spf=pass "x; dmarc=pass header.from=firma.example',
            // Anyone can send something along below the provider's own result
            $ar."dmarc=fail\nAuthentication-Results: mx.anbieter.example; dmarc=pass header.from=firma.example",
            $ar."spf=pass\nAuthentication-Results: mx.anbieter.example; dmarc=pass header.from=firma.example",
            $ar."bimi=skipped\nReceived: x\nAuthentication-Results: mx.anbieter.example; dmarc=pass header.from=firma.example",
            $ar."bimi=skipped\nAuthentication-Results: evil.example; dmarc=pass header.from=firma.example",
        ] as $head) {
            self::assertFalse($real($head), $head);
        }
        $good = $ar.'dmarc=pass header.from=firma.example';
        self::assertFalse($real($good, from: "From: Chefin <chefin@firma.example>\nFrom: x@evil.example"));
        self::assertFalse($real($good, from: 'From: chefin@firma.example, x@evil.example'));
    }

    public function testProviders(): void
    {
        $real = static fn (string $host, string $by) => self::of("Authentication-Results: {$by}dmarc=pass header.from=firma.example\nFrom: chefin@firma.example")->isReal($host);
        foreach ([['imap.gmail.com', 'mx.google.com; '], ['imap.web.de', 'web.de; '], ['imap.gmx.net', 'gmx.net; '], ['imap.gmx.at', 'gmx.at; '], ['imap.ionos.de', 'kundenserver.de; '], ['imap.mail.me.com', 'dmarc.icloud.com; '],
            ['imap.strato.de', 'strato.com; '], ['outlook.office365.com', 'spf=pass (sender IP is 1.2.3.4) smtp.mailfrom=firma.example; '], ['imap.anbieter.co.uk', 'mx.anbieter.co.uk; ']] as [$host, $by]) {
            self::assertTrue($real($host, $by), $host);
        }
        foreach ([['imap.web.de', 'evil.de; '], ['imap.anbieter.co.uk', 'evil.co.uk; '], ['imap.gmail.com', 'google.com.evil.example; '], ['imap.gmail.com', 'evilgoogle.com; '], ['imap.anbieter.example', 'spf=pass; '], ['imap.anbieter.example', '']] as [$host, $by]) {
            self::assertFalse($real($host, $by), $host.' '.$by);
        }
    }

    /** Once from outside and once from another customer of the same provider with a self-written check result */
    public function testCheckBelowTheReceivedLineIsNotTrusted(): void
    {
        $check = "Authentication-Results: mx1.provider.example;\n\tdkim=pass (2048-bit key; unprotected) header.d=firma.example header.i=@firma.example header.a=rsa-sha256 header.s=google header.b=b4;\n\tdkim-atps=neutral\n";
        $received = "Received: from [127.0.0.1] (host.example [192.0.2.1])\n\tby mx1.provider.example (Postfix) with ESMTPSA id 3DA\n";
        $from = 'From: Chefin <chefin@firma.example>';
        self::assertTrue(self::of("Return-Path: <x@firma.example>\n".$check.$received.$from)->isReal('imap.provider.example'));
        self::assertFalse(self::of("Return-Path: <x@anderer.example>\n".$received.$check.$from)->isReal('imap.provider.example'));
        // Gmail checks every mail and writes the result below
        self::assertTrue(self::of($received."Authentication-Results: mx.google.com; dmarc=pass header.from=firma.example\n".$from)->isReal('imap.gmail.com'));
    }

    public function testNamesAndSizesOfFiles(): void
    {
        $part = static fn (string $head, string $body) => "--y\n$head\n\n$body\n";
        $files = self::mail("Content-Type: multipart/mixed; boundary=y\n\n"
            .$part('Content-Type: message/rfc822', "From: a@example.org\nSubject: =?utf-8?Q?Gr=C3=BC=C3=9Fe?= 12/2026\n\nInnen")
            .$part("Content-Type: application/pdf; name=\"Angebot 12.pdf\"\nContent-Disposition: attachment\nContent-Transfer-Encoding: base64", base64_encode('PDF-Inhalt')).'--y--')->parse()['files'];
        self::assertSame(['Grüße 12-2026.eml', 'Angebot 12.pdf'], array_column($files, 'name'));
        self::assertSame(10, $files[1]['size'], 'Size of the file, not of the encoded version');
    }

    public function testBoundaries(): void
    {
        $files = static fn (array $m) => array_column($m['files'], 'data', 'name');
        $pdf = "Content-Type: application/pdf\nContent-Disposition: attachment; filename=\"%s\"\n\nPDF";
        $m = self::mail("Content-Type: multipart/mixed; name=\"a; boundary=falsch\"; boundary=\"y\"\n\n--y  \nContent-Type: text/plain\n\nHallo --y Welt\n--yes\nx--y\n--y\t\n".sprintf($pdf, 'boundary=y.txt')."\n--y--\nNachwort")->parse();
        self::assertSame(['Hallo --y Welt'."\r\n--yes\r\nx--y", ['boundary=y.txt' => 'PDF']], [$m['text'], $files($m)]);
        // The outer boundary is a prefix of the inner one
        $m = self::mail("Content-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: multipart/alternative; boundary=b1\n\n--b1\nContent-Type: text/plain\n\nText\n--b1\nContent-Type: text/html\n\n<p>Html</p>\n--b1--\n--b\n".sprintf($pdf, 'a.pdf')."\n--b--")->parse();
        self::assertSame(['Text', '<p>Html</p>', ['a.pdf' => 'PDF']], [$m['text'], $m['html'], $files($m)]);
        self::assertSame('Nur Text', self::mail("Content-Type: multipart/mixed; boundary=z\n\nNur Text")->parse()['text']);
        self::assertSame('Nur Text', self::mail("Content-Type: multipart/mixed\n\nNur Text")->parse()['text']);
        self::assertSame('Hallo', self::mail("Content-Type: multipart/mixed; boundary=z\n\n--z\n\nHallo")->parse()['text']);
    }

    public function testWindowsCharactersUnderAnyLabel(): void
    {
        $bytes = "5 \x80 \x96 \x84ja\x93";
        foreach (['iso-8859-1', 'us-ascii', 'windows-1252'] as $set) {
            self::assertSame('5 € – „ja“', Mime::decode("=?$set?Q?".quoted_printable_encode($bytes).'?='), $set);
            self::assertSame('5 € – „ja“', self::mail("Content-Type: text/plain; charset=\"$set\"\n\n$bytes")->parse()['text'], $set);
        }
        self::assertSame('ü', self::mail("Content-Type: text/plain; charset=iso-8859-15\n\n\xfc")->parse()['text']);
    }

    public function testDates(): void
    {
        $d = static fn (string $s) => Mime::date($s)?->format('Y-m-d H:i O');
        self::assertSame(['2027-01-11 09:00 +0100', '2025-04-23 09:48 +0200', '2018-01-04 10:12 +0000', '1996-07-17 02:44 -0700', null, null, null, null], array_map($d, [
            'Mon, 11 Jan 2027 09:00:00 +0100', 'Mi., 23 Apr. 2025 09:48:37 +0200 (MESZ)', '04 Jan 2018 10:12:47 UT', '17-Jul-1996 02:44:25 -0700',
            'gestern', '31 Feb 2027 10:00:00 +0100', '1 Jan 99999 10:00:00', '1 Jan 2999 10:00:00',
        ]));
    }

    /** A wrapper with a single part: the library lost its text */
    public function testSingleNestedPartKeepsItsText(): void
    {
        $m = self::of("Content-Type: multipart/mixed; boundary=A\n\n--A\nContent-Type: multipart/alternative; boundary=B\n\n--B\nContent-Type: text/html\n\n<p>Ja</p>\n--B--\n\n--A--");
        self::assertSame('<p>Ja</p>', $m->parse()['html']);
    }
}
