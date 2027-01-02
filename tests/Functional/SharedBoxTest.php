<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;
use App\Tasks\Clock;

/** Anna is an admin without access. */
final class SharedBoxTest extends WorkspaceTestCase
{
    private Member $anna;
    private Member $ben;
    private Member $clara;
    private int $box;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 10:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->ben = $this->member('ben');
        $this->clara = $this->member('clara');
        $a = new MailAccount(null, MailAccount::SHARED, 'Info', 'info@firma.example', 'Firma');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', 'info@firma.example');
        $a->setPassword('demo');
        $this->em()->persist($a);
        $this->em()->persist(new SharedAccess($a, $this->ben));
        $this->em()->persist(new SharedAccess($a, $this->clara));
        $this->em()->flush();
        $this->box = (int) $a->getId();
        static::getContainer()->get(DemoGateway::class)->reset($a);
        $this->client->loginUser($this->ben);
    }

    /** @param list<string> $refs */
    private function put(string $subject, string $from = 'kunde@x.example', string $date = '2027-01-11T09:00:00+01:00', array $refs = [], string $folder = 'INBOX'): string
    {
        $id = 'm'.(++$this->n).'@x.example';
        $a = $this->em()->find(MailAccount::class, $this->box) ?? throw new \LogicException();
        static::getContainer()->get(DemoGateway::class)->put($a, $folder, ['from' => 'Kunde', 'fromAddr' => $from, 'to' => [['name' => '', 'addr' => 'info@firma.example']], 'cc' => [], 'subject' => $subject, 'date' => $date, 'seen' => false,
            'messageId' => $id, 'inReplyTo' => '', 'references' => $refs, 'html' => 'Hallo', 'text' => 'Hallo', 'attachments' => []]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function list(string $q = ''): array { return $this->ok('GET', "/api/mail/{$this->box}/list$q"); }

    /** @return array<string, mixed> the conversation with this subject */
    private function thread(string $subject, string $q = ''): array
    {
        foreach ($this->list($q)['threads'] as $t) {
            if (str_ends_with($t['subject'], $subject)) {
                return $t;
            }
        }
        self::fail("“{$subject}” is not in the list");
    }

    /** @param array<string, mixed> $t @return array<string, mixed> */
    private function act(string $do, array $t, string $folder = 'INBOX'): array
    {
        return $this->ok('POST', "/api/mail/{$this->box}/case", ['do' => $do, 'items' => [['thread' => $t['thread'], 'folder' => $folder, 'uids' => $t['uids']]]]);
    }

    /** @param array<string, mixed> $x */
    private function reply(array $t, array $x = []): void
    {
        $this->ok('POST', "/api/mail/{$this->box}/send", $x + ['to' => ['kunde@x.example'], 'subject' => 'Re: '.$t['subject'], 'html' => 'Gern', 'inReplyTo' => $t['messageId'], 'references' => [$t['messageId']], 'thread' => $t['thread'], 'uids' => $t['uids']]);
    }

    /** @return array<string, mixed> */
    private function state(string $subject, string $q = ''): array { return $this->thread($subject, $q)['state']; }

    public function testTakeFreeAndCount(): void
    {
        $this->put('Anfrage');
        $this->put('Rechnung');
        self::assertSame(2, $this->list()['open']);
        self::assertSame(['open', null], [$this->state('Anfrage')['status'], $this->state('Anfrage')['by']]);
        $this->act('take', $this->thread('Anfrage'));
        $s = $this->state('Anfrage');
        self::assertSame(['work', $this->ben->getId(), false, null], [$s['status'], $s['by'], $s['answered'], $s['live']]);
        self::assertStringStartsWith('2027-01-11T10:00', $s['since']);
        self::assertSame(1, $this->list()['open']);
        self::assertSame(1, $this->ok('GET', '/api/mail/accounts')[0]['unread']);
        self::assertSame(1, array_column($this->ok('GET', "/api/mail/{$this->box}/folders"), 'unread', 'special')['in']);
        $this->client->loginUser($this->clara);
        $this->act('free', $this->thread('Anfrage'));
        self::assertSame('open', $this->state('Anfrage')['status']);
    }

    /** A mail from outside carrying our own address and ID is not a reply from us */
    public function testForgedOwnAddressIsNoAnswer(): void
    {
        $this->put('Anfrage');
        $this->em()->persist(new \App\Entity\MailSentBy($this->em()->find(MailAccount::class, $this->box) ?? throw new \LogicException(), 'm2@x.example', $this->ben));
        $this->em()->flush();
        $this->put('Re: Anfrage', 'info@firma.example', '2027-01-11T09:30:00+01:00', ['m1@x.example']);
        $t = $this->thread('Anfrage');
        self::assertFalse($t['state']['answered']);
        $r = $this->ok('GET', "/api/mail/{$this->box}/thread?folder=INBOX&uids=".implode(',', $t['uids']).'&thread='.$t['thread']);
        self::assertSame([false, null, false], [$r['state']['answered'], $r['messages'][1]['sentBy'], $r['messages'][1]['own']]);
    }

    public function testTakingOverTellsThePerson(): void
    {
        $this->put('Anfrage');
        $this->act('take', $this->thread('Anfrage'));
        $this->client->loginUser($this->clara);
        $this->act('take', $this->thread('Anfrage'));
        $s = $this->state('Anfrage');
        self::assertSame([$this->clara->getId(), $this->ben->getId(), false], [$s['by'], $s['from'], $s['news']]);
        // Ben sees the hint until he looks; mails opened automatically do not count
        $this->client->loginUser($this->ben);
        $t = $this->thread('Anfrage');
        self::assertTrue($t['state']['news']);
        $url = "/api/mail/{$this->box}/thread?folder=INBOX&uids={$t['uids'][0]}&thread={$t['thread']}";
        self::assertTrue($this->ok('GET', $url.'&peek=1')['state']['news']);
        self::assertTrue($this->ok('GET', $url)['state']['news']);
        self::assertFalse($this->state('Anfrage')['news']);
    }

    public function testReplyingMakesResponsibleOnlyIfNobodyIs(): void
    {
        $this->put('Anfrage');
        $t = $this->thread('Anfrage');
        self::assertSame(['took' => true, 'by' => $this->ben->getId()], $this->ok('POST', "/api/mail/{$this->box}/lock", ['thread' => $t['thread']]));
        $s = $this->state('Anfrage');
        self::assertSame(['work', $this->ben->getId(), $this->ben->getId()], [$s['status'], $s['by'], $s['live']]);

        $this->client->loginUser($this->clara);
        $this->refused(409, 'POST', "/api/mail/{$this->box}/lock", ['thread' => $t['thread']], 'Ben antwortet gerade');
        foreach (['take', 'free', 'done'] as $do) {
            $this->refused(409, 'POST', "/api/mail/{$this->box}/case", ['do' => $do, 'items' => [['thread' => $t['thread'], 'folder' => 'INBOX', 'uids' => $t['uids']]]], 'Ben antwortet gerade');
        }
        // Without a sign of life the lock ends by itself
        Clock::set('2027-01-11 10:05');
        $s = $this->state('Anfrage');
        self::assertSame([null, $this->ben->getId()], [$s['live'], $s['by']]);

        self::assertFalse($this->ok('POST', "/api/mail/{$this->box}/lock", ['thread' => $t['thread']])['took']);
        $this->reply($t);
        $s = $this->state('Anfrage');
        self::assertSame(['work', $this->ben->getId(), true, null], [$s['status'], $s['by'], $s['answered'], $s['live']]);
    }

    public function testOpeningAReplyWithoutWritingChangesNothing(): void
    {
        $this->put('Anfrage');
        $key = $this->thread('Anfrage')['thread'];
        $this->ok('POST', "/api/mail/{$this->box}/lock", ['thread' => $key]);
        $this->ok('POST', "/api/mail/{$this->box}/lock", ['thread' => $key, 'mode' => 'unlock', 'free' => true]);
        self::assertSame(['open', null], [$this->state('Anfrage')['status'], $this->state('Anfrage')['live']]);
    }

    public function testDoneClearsTheInboxAndCanBeUndone(): void
    {
        $first = $this->put('Anfrage', date: '2027-01-08T09:00:00+01:00');
        $this->put('Re: Anfrage', refs: [$first]);
        $this->act('take', $this->thread('Anfrage'));
        // Only one of the two mails is named: the whole conversation is done
        $t = $this->thread('Anfrage');
        self::assertCount(2, $t['uids']);
        $this->client->loginUser($this->clara);
        $undo = $this->act('done', ['uids' => [$t['uids'][0]]] + $t);
        self::assertSame([], $this->list()['threads']);
        $done = $this->thread('Anfrage', '?done=1');
        self::assertSame([2, 'done', $this->ben->getId(), $this->clara->getId()], [$done['count'], $done['state']['status'], $done['state']['by'], $done['state']['doneBy']]);

        $this->ok('POST', "/api/mail/{$this->box}/case", ['do' => 'undo', 'items' => $undo['items']]);
        $s = $this->state('Anfrage');
        self::assertSame(['work', $this->ben->getId()], [$s['status'], $s['by']]);
        self::assertSame(2, $this->thread('Anfrage')['count']);

        $this->act('done', $this->thread('Anfrage'));
        $this->act('reopen', $this->thread('Anfrage', '?done=1'), 'Archive');
        self::assertSame('open', $this->state('Anfrage')['status']);
        self::assertSame([], $this->list('?done=1')['threads']);
    }

    public function testSendAndDone(): void
    {
        $this->put('Anfrage');
        $this->reply($this->thread('Anfrage'), ['done' => true]);
        self::assertSame([], $this->list()['threads']);
        self::assertSame($this->ben->getId(), $this->state('Anfrage', '?done=1')['doneBy']);
    }

    public function testCustomerWritesAgain(): void
    {
        $id = $this->put('Anfrage');
        $this->act('take', $this->thread('Anfrage'));
        $this->client->loginUser($this->clara);
        $this->act('done', $this->thread('Anfrage'));
        $this->put('Anfrage', 'andere@y.example');
        self::assertSame('open', $this->state('Anfrage')['status']);
        self::assertCount(1, $this->list('?done=1')['threads']);

        $this->put('Re: Anfrage', refs: [$id], date: '2027-01-11T12:00:00+01:00');
        $t = array_values(array_filter($this->list()['threads'], static fn (array $t) => 'kunde@x.example' === $t['fromAddr']))[0];
        self::assertSame(['work', $this->ben->getId(), 2], [$t['state']['status'], $t['state']['by'], $t['count']], 'back with Ben, with the earlier emails');
        self::assertSame([], $this->list('?done=1')['threads']);
    }

    public function testComesBackOpenWhenThePersonIsAwayOrGone(): void
    {
        $id = $this->put('Anfrage');
        $this->act('take', $this->thread('Anfrage'));
        $this->ok('POST', '/api/presence', ['kind' => 'away', 'from' => '2027-01-11', 'to' => '2027-01-11', 'set' => true]);
        self::assertTrue($this->state('Anfrage')['away']);
        $this->act('done', $this->thread('Anfrage'));
        $this->put('Re: Anfrage', refs: [$id], date: '2027-01-11T12:00:00+01:00');
        self::assertSame('open', $this->state('Anfrage')['status']);

        $this->client->loginUser($this->clara);
        $this->act('take', $this->thread('Anfrage'));
        $this->client->loginUser($this->anna);
        $this->ok('PATCH', '/api/admin/shared/'.$this->box, ['members' => [$this->ben->getId()]]);
        $this->client->loginUser($this->ben);
        self::assertSame(['open', null], [$this->state('Anfrage')['status'], $this->state('Anfrage')['by']]);
        self::assertSame(1, $this->list()['open']);
    }

    public function testOnlyTheTeamOfTheMailbox(): void
    {
        $this->put('Vertraulich');
        $t = $this->thread('Vertraulich');
        $calls = [['GET', '/list'], ['GET', '/list?done=1'], ['GET', '/folders'], ['GET', '/search?q=vertraulich'], ['GET', "/thread?folder=INBOX&uids={$t['uids'][0]}"], ['GET', "/body?folder=INBOX&uid={$t['uids'][0]}"], ['GET', "/attachment?folder=INBOX&uid={$t['uids'][0]}&index=0"],
            ['POST', '/case', ['do' => 'take', 'items' => [['thread' => $t['thread'], 'folder' => 'INBOX', 'uids' => $t['uids']]]]], ['POST', '/lock', ['thread' => $t['thread']]], ['POST', '/action', ['folder' => 'INBOX', 'uids' => $t['uids'], 'action' => 'trash']],
            ['POST', '/send', ['to' => ['a@x.example'], 'subject' => 'x', 'html' => 'x']], ['POST', '/draft', ['subject' => 'x']], ['DELETE', '/draft?uid=1'], ['POST', '/folders', ['action' => 'create', 'path' => 'X']]];
        $none = function (string $who, int $status) use ($calls): void {
            foreach ($calls as $c) {
                $r = $this->api($c[0], "/api/mail/{$this->box}{$c[1]}", $c[2] ?? null);
                self::assertSame($status, $this->httpStatus(), "$who: $c[0] $c[1]");
                self::assertStringNotContainsString('Vertraulich', (string) json_encode($r));
            }
        };
        $this->client->loginUser($this->anna);
        $none('Admin ohne Zugriff', 404);
        self::assertSame([], $this->ok('GET', '/api/mail/accounts'));
        $this->ok('PATCH', '/api/admin/shared/'.$this->box, ['members' => [$this->clara->getId()]]);
        $this->client->loginUser($this->ben);
        $none('nach Entzug', 404);
        $this->client->getCookieJar()->clear();
        $none('abgemeldet', 302);
        $this->client->loginUser($this->clara);
        self::assertSame('open', $this->state('Vertraulich')['status'], 'None of it had any effect');
    }

    public function testNobodyInterferesWhileSomeoneWrites(): void
    {
        $this->put('Anfrage');
        $t = $this->thread('Anfrage');
        $this->client->loginUser($this->clara);
        $undo = $this->act('take', $t)['items'];
        $this->client->loginUser($this->ben);
        $this->ok('POST', "/api/mail/{$this->box}/lock", ['thread' => $t['thread']]);
        $this->client->loginUser($this->clara);
        $this->api('POST', "/api/mail/{$this->box}/case", ['do' => 'undo', 'items' => $undo]);
        self::assertSame(409, $this->httpStatus());
        $this->api('POST', "/api/mail/{$this->box}/send", ['to' => ['kunde@x.example'], 'subject' => 'x', 'html' => 'x', 'thread' => $t['thread']]);
        self::assertSame(409, $this->httpStatus());
        self::assertSame(0, $this->list('?folder=Sent')['total']);
    }

    public function testFilteredListKeepsTheCount(): void
    {
        $this->put('Eins');
        $x = $this->thread('Eins');
        $this->put('Zwei');
        $this->ok('POST', "/api/mail/{$this->box}/action", ['folder' => 'INBOX', 'uids' => $x['uids'], 'action' => 'read']);
        self::assertSame(2, $this->list()['open']);
        $r = $this->list('?filter=unread');
        self::assertCount(1, $r['threads']);
        self::assertArrayNotHasKey('open', $r);
        self::assertSame(2, $this->ok('GET', '/api/mail/accounts')[0]['unread']);
    }

    public function testStaleListDoesNotReopen(): void
    {
        $this->put('Anfrage');
        $t = $this->thread('Anfrage');
        $this->act('done', $t);
        $a = $this->em()->find(MailAccount::class, $this->box) ?? throw new \LogicException();
        $r = static::getContainer()->get(\App\Mail\SharedBox::class)->inbox($a, [$t], $this->em()->find(Member::class, $this->clara->getId()) ?? throw new \LogicException());
        self::assertSame([[], 0, false], [$r['threads'], $r['open'], $r['back']]);
        self::assertSame('done', $this->state('Anfrage', '?done=1')['status']);
    }

    public function testNonsense(): void
    {
        $this->put('Anfrage');
        $t = $this->thread('Anfrage');
        $this->refused(404, 'POST', "/api/mail/{$this->box}/case", ['do' => 'take', 'items' => [['thread' => 'x']]]);
        $this->refused(404, 'POST', "/api/mail/{$this->box}/case", ['do' => 'take', 'items' => ['x']]);
        $this->refused(502, 'POST', "/api/mail/{$this->box}/case", ['do' => 'sprengen', 'items' => [['thread' => $t['thread'], 'uids' => $t['uids']]]]);
        $this->ok('POST', "/api/mail/{$this->box}/case", ['do' => 'undo', 'items' => [['thread' => $t['thread'], 'prev' => ['status' => 'work', 'by' => $this->anna->getId()]]]]);
        self::assertSame('open', $this->state('Anfrage')['status']);
    }
}
