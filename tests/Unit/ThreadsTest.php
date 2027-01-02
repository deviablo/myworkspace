<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Mail\Mime;
use App\Mail\Threads;
use PHPUnit\Framework\TestCase;

final class ThreadsTest extends TestCase
{
    /** @param list<string> $refs @return array<string, mixed> */
    private static function m(int $uid, string $from, string $to, string $subject, string $id, array $refs = [], string $re = ''): array
    {
        return ['uid' => $uid, 'fromAddr' => $from, 'to' => [['name' => '', 'addr' => $to]], 'cc' => [], 'subject' => $subject, 'messageId' => $id, 'references' => $refs, 'inReplyTo' => $re, 'seen' => true, 'att' => false];
    }

    /** @param list<array<string, mixed>> $items @return list<list<int>> */
    private static function uids(array $items): array { return array_column(Threads::group($items), 'uids'); }

    public function testSameSubjectFromTwoCustomersStaysApart(): void
    {
        $a = self::m(1, 'a@kunde.example', 'info@wir.example', 'Anfrage', 'a1@x');
        $b = self::m(2, 'b@kunde.example', 'info@wir.example', 'Anfrage', 'b1@x');
        self::assertSame([[2], [1]], self::uids([$b, $a]));
        $re = self::m(3, 'info@wir.example', 'a@kunde.example', 'Re: Anfrage', 'w1@x', ['a1@x'], 'a1@x');
        self::assertTrue(Threads::belongs($re, [$a], Threads::key($a)));
        self::assertFalse(Threads::belongs($re, [$b], Threads::key($b)));
        $re2 = self::m(4, 'info@wir.example', 'b@kunde.example', 'Re: Anfrage', 'w2@x', ['b1@x'], 'b1@x');
        self::assertSame([[4], [3]], self::uids([$re2, $re]));
    }

    public function testRepliesFindTheirConversation(): void
    {
        $a = self::m(1, 'a@kunde.example', 'info@wir.example', 'Anfrage', 'a1@x');
        $a2 = self::m(5, 'a@kunde.example', 'info@wir.example', 'AW: Anfrage', 'a2@x', ['a1@x', 'w1@x'], 'w1@x');
        $a3 = self::m(6, 'a@kunde.example', 'info@wir.example', 'Neuer Betreff', 'a3@x', ['a1@x', 'w1@x', 'a2@x'], 'a2@x');
        self::assertSame([[6, 5, 1]], self::uids([$a3, $a2, $a]));
        self::assertSame(Threads::key($a), Threads::group([$a3, $a2, $a])[0]['thread'], 'The id stays that of the first message');
        // Programs that send no reference at all or only the last one
        $bare = self::m(7, 'a@kunde.example', 'info@wir.example', 'Re: Anfrage', 'a4@x');
        $last = self::m(8, 'a@kunde.example', 'info@wir.example', 'Re: Anfrage', 'a5@x', [], 'w1@x');
        self::assertSame([[8, 7, 1]], self::uids([$last, $bare, $a]));
    }

    /** "Re:Re:Re:…" in every mail must not hold up the inbox */
    public function testEndlessPrefixesAreCheap(): void
    {
        self::assertSame(['anfrage', 'anfrage', 'reise', ''], array_map(Threads::normSubject(...), ['Re: AW:Fwd: Re[2] : Anfrage ', 'Anfrage', 'Reise', 'Re:']));
        $l = [];
        for ($i = 0; $i < 200; ++$i) {
            $l[] = self::m($i + 1, "a$i@kunde.example", 'info@wir.example', str_repeat('Re:', 1000).'x', "m$i@x");
        }
        $start = microtime(true);
        $g = Threads::group($l);
        foreach ($g as $t) {
            Threads::belongs($l[0], [$t], $t['thread']);
        }
        self::assertCount(200, $g);
        self::assertLessThan(1, microtime(true) - $start);
    }

    public function testForeignTextStaysInsideTheSearch(): void
    {
        self::assertSame('Hallo A1 DELETE INBOX', \App\Mail\ImapGateway::quote("Hallo\r\nA1 DELETE INBOX"));
        self::assertSame('a\\" UNSEEN \\\\', \App\Mail\ImapGateway::quote('a" UNSEEN \\'));
    }

    public function testReferencesAreReadWithSpacesAndCommas(): void
    {
        self::assertSame(['a@x', 'b@x', 'c@x'], Mime::ids("<a@x>, <b@x>\r\n <c@x>"));
        self::assertSame([], Mime::ids(''));
    }
}
