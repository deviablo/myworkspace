<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\MailOutbox;
use App\Entity\Member;
use App\Mail\DemoGateway;
use App\Mail\ImapGateway;
use App\Mail\MailService;
use App\Security\Crypto;
use App\Security\NetGuard;

final class OutboxTest extends WorkspaceTestCase
{
    public function testRetryReachesBccWithoutRevealingIt(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        // Nothing listens on port 1: the mail goes to the outbox
        $r = $this->mail()->send($a, $anna, ['to' => ['Kunde <kunde@example.de>'], 'cc' => ['kopie@example.de'], 'bcc' => ['Chefin <blind@example.de>'], 'subject' => 'Angebot', 'html' => '<p>Hallo</p>']);
        self::assertFalse($r['sent']);
        self::assertSame(1, $this->em()->getRepository(MailOutbox::class)->count([]));

        $got = $this->retry($a);
        self::assertSame(['kunde@example.de', 'kopie@example.de', 'blind@example.de'], $got['rcpt']);
        self::assertStringContainsString('Subject: Angebot', $got['data']);
        self::assertStringNotContainsString('blind@example.de', $got['data'], 'The others do not see the blind copy');
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));
    }

    public function testNothingIsSentWithoutTheChosenEncryption(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $got = $this->serve(function (int $port) use ($a, $anna): void {
            $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', $port, 'starttls', 'anna');
            self::assertFalse($this->mail()->send($a, $anna, ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => [], 'subject' => 'Angebot', 'html' => 'Geheim'])['sent']);
        });
        self::assertSame(['rcpt' => [], 'data' => ''], $got);
    }

    public function testRefusedMailIsReportedAtOnce(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $_ENV['WORKSPACE_ALLOW_INTERNAL_MAIL'] = '1';
        try {
            foreach (['550 5.1.1 Gibt es nicht' => 'nimmt diese E-Mail nicht an: 550 5.1.1 Gibt es nicht', '535 Falsches Passwort' => 'hat die Anmeldung abgelehnt'] as $no => $say) {
                $this->serve(function (int $port) use ($a, $anna, $say): void {
                    $a = $this->em()->find(MailAccount::class, $a->getId()) ?? throw new \LogicException();
                    $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', $port, 'none', 'anna');
                    $this->em()->flush();
                    $this->client->loginUser($anna);
                    $this->refused(422, 'POST', '/api/mail/'.$a->getId().'/send', ['to' => ['falsch@example.de'], 'subject' => 'Angebot', 'html' => 'Hallo'], $say);
                }, $no);
            }
        } finally {
            unset($_ENV['WORKSPACE_ALLOW_INTERNAL_MAIL']);
        }
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));
    }

    /** Giving up means a notice in one's own inbox with the mail attached */
    public function testUndeliverableMailComesBack(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $send = fn () => $this->mail()->send($a, $anna, ['to' => ['falsch@example.de'], 'cc' => [], 'bcc' => ['auch-falsch@example.de'], 'subject' => 'Angebot', 'html' => 'Hallo']);
        $demo = static::getContainer()->get(DemoGateway::class);
        $send();
        $this->serve(function (int $port) use ($a, $demo): void {
            $a->setServer('demo', 1, 'none', '127.0.0.1', $port, 'none', 'anna');
            $demo->reset($a);
            self::assertSame(0, $this->mail()->retryOutbox());
        }, '550 Gibt es nicht');
        $in = $demo->list($a, 'INBOX', 1, 50, 'all', '')['items'];
        self::assertSame(['Nicht zugestellt: Angebot'], array_column($in, 'subject'));
        $m = $demo->message($a, 'INBOX', $in[0]['uid'], false) ?? [];
        self::assertStringContainsString('falsch@example.de, auch-falsch@example.de', $m['text'], 'blind copies too');
        self::assertStringContainsString('550 Gibt es nicht', $m['text']);
        self::assertStringContainsString('wieder unter „Entwürfe“', $m['text']);
        self::assertSame(['Angebot'], array_column($demo->list($a, 'Drafts', 1, 50, 'all', '')['items'], 'subject'));
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));

        $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', 1, 'none', 'anna');
        $send();
        $a->setServer('demo', 1, 'none', '127.0.0.1', 1, 'none', 'anna');
        $this->em()->flush();
        $this->mail()->retryOutbox();
        self::assertSame(1, $this->em()->getRepository(MailOutbox::class)->count([]));
        $this->em()->getConnection()->executeStatement('UPDATE mail_outbox SET created_at = ?, next_try = NULL', [(new \DateTimeImmutable('-49 hours'))->format('Y-m-d H:i:s')]);
        $this->em()->clear();
        $this->mail()->retryOutbox();
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));
        self::assertCount(2, $demo->list($a, 'INBOX', 1, 50, 'all', '')['items']);
    }

    public function testOneStuckMailboxDoesNotBlockTheOthers(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $b = $this->account($anna);
        $new = ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => [], 'subject' => 'x', 'html' => 'x'];
        for ($i = 0; $i < 25; ++$i) {
            $this->mail()->send($a, $anna, $new);
        }
        $this->mail()->send($b, $anna, $new);
        self::assertSame(['kunde@example.de'], $this->retry($b)['rcpt']);
        self::assertSame([1, ...array_fill(0, 24, 0)], array_map(intval(...), $this->em()->getConnection()->fetchFirstColumn('SELECT tries FROM mail_outbox ORDER BY id')), 'One attempt is enough to see that the server is missing');
        $wait = array_map(MailOutbox::pause(...), range(0, 8));
        self::assertSame([5, 10, 20, 40, 80, 160, 320, 360, 360], $wait);
    }

    public function testBccAloneIsSentToo(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $this->mail()->send($a, $anna, ['to' => [], 'cc' => [], 'bcc' => ['blind@example.de'], 'subject' => 'Rundmail', 'html' => '<p>Hallo</p>']);
        self::assertSame(['blind@example.de'], $this->retry($a)['rcpt']);
    }

    public function testRetriedMailIsFiledAsSent(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $r = $this->mail()->send($a, $anna, ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => ['blind@example.de'], 'subject' => 'Angebot', 'html' => '<p>Hallo</p>']);

        // Sending uses the mail server, the mailbox itself is the demo one
        self::assertSame(['kunde@example.de', 'blind@example.de'], $this->retry($a, 'demo')['rcpt']);
        $sent = static::getContainer()->get(DemoGateway::class)->list($a, 'Sent', 1, 50, '', 'Angebot')['items'];
        self::assertSame([[$r['messageId'], true]], array_map(static fn ($m) => [$m['messageId'], $m['seen']], $sent));
    }

    public function testLateAnswerIsNoReasonToSendTwice(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $got = $this->serve(function (int $port) use ($a, $anna): void {
            $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', $port, 'none', 'anna');
            self::assertTrue($this->mail()->send($a, $anna, ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => [], 'subject' => 'Spät', 'html' => 'x'])['sent']);
        }, 'after=11');
        self::assertSame(['kunde@example.de'], $got['rcpt']);
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));
    }

    /** Handed over but never confirmed: nobody knows, so it is not sent again automatically */
    public function testUnconfirmedMailIsNeverRepeated(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $d = ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => ['blind@example.de'], 'subject' => 'Angebot', 'html' => 'x'];
        $this->serve(function (int $port) use ($a, $anna, $d): void {
            $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', $port, 'none', 'anna');
            try {
                $this->mail()->send($a, $anna, $d);
                self::fail('That is left open');
            } catch (\App\Mail\Refused $e) {
                self::assertSame('mail.maybe_sent', $e->getMessage());
            }
        }, 'after=gone');
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));

        $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', 1, 'none', 'anna');
        $this->mail()->send($a, $anna, $d);
        $demo = static::getContainer()->get(DemoGateway::class);
        $this->serve(function (int $port) use ($a, $demo): void {
            $a->setServer('demo', 1, 'none', '127.0.0.1', $port, 'none', 'anna');
            $demo->reset($a);
            self::assertSame(0, $this->mail()->retryOutbox());
        }, 'after=gone');
        self::assertSame(['Vielleicht gesendet: Angebot'], array_column($demo->list($a, 'INBOX', 1, 50, 'all', '')['items'], 'subject'));
        self::assertSame(['Angebot'], array_column($demo->list($a, 'Drafts', 1, 50, 'all', '')['items'], 'subject'));
        self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));
    }

    public function testInterruptedRunsDoNotRepeat(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $demo = static::getContainer()->get(DemoGateway::class);
        // State left by the interrupted run => what the next one reports; the copy is not attempted twice
        foreach ([[MailOutbox::MAYBE, 0, 'Vielleicht gesendet: x', 1], [MailOutbox::FAILED, 1, 'Nicht zugestellt: x', 0]] as [$state, $copied, $subject, $drafts]) {
            $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', 1, 'none', 'anna');
            $this->mail()->send($a, $anna, ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => [], 'subject' => 'x', 'html' => 'x']);
            $this->em()->getConnection()->executeStatement('UPDATE mail_outbox SET state = ?, copied = ?', [$state, $copied]);
            $a->setServer('demo', 1, 'none', '127.0.0.1', 1, 'none', 'anna');
            $this->em()->flush();
            $demo->reset($a);
            self::assertSame(0, $this->mail()->retryOutbox());
            self::assertSame([$subject], array_column($demo->list($a, 'INBOX', 1, 50, 'all', '')['items'], 'subject'));
            self::assertCount($drafts, $demo->list($a, 'Drafts', 1, 50, 'all', '')['items']);
            self::assertSame(0, $this->em()->getRepository(MailOutbox::class)->count([]));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function memory(): iterable
    {
        yield 'wenig' => ['128M'];
        yield 'üblich' => ['256M'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('memory')]
    public function testLargestMailFitsIntoMemory(string $limit): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $db = $this->em()->getConnection();
        $packet = $db->fetchOne('SELECT @@GLOBAL.max_allowed_packet');
        $run = static function (string $do) use ($limit, $a, $anna): string {
            exec('WORKSPACE_ALLOW_INTERNAL_MAIL=1 '.implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, '-d', 'memory_limit='.$limit, __DIR__.'/../Support/outbox-run.php', $do, (string) $a->getId(), (string) $anna->getId()])).' 2>&1', $out);

            return implode("\n", $out);
        };
        $imap = new \App\Tests\Support\ImapServer([]);
        try {
            $db->executeStatement('SET GLOBAL max_allowed_packet = 268435456');
            foreach ([[], ['550 Gibt es nicht']] as $answer) {
                $a->setServer('127.0.0.1', $imap->port, 'none', '127.0.0.1', 1, 'none', 'anna');
                $this->em()->flush();
                self::assertSame('mail.outbox', $run('send'));
                $this->serve(function (int $port) use ($a, $imap, $run, $answer): void {
                    $a->setServer('127.0.0.1', $imap->port, 'none', '127.0.0.1', $port, 'none', 'anna');
                    $this->em()->flush();
                    self::assertSame('raus: '.($answer ? 0 : 1), $run('retry'));
                }, ...$answer);
                self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM mail_outbox'));
            }
        } finally {
            $db->executeStatement('SET GLOBAL max_allowed_packet = '.(int) $packet);
        }
        $g = new ImapGateway(new NetGuard(true, 'test'));
        self::assertSame(['Groß'], array_column($g->list($a, 'Sent', 1, 9, 'all', '')['items'], 'subject'));
        self::assertSame([['Groß', 'blind@example.de']], array_map(static fn (array $m) => [$m['subject'], ($g->message($a, 'Entw&APw-rfe', $m['uid'], false) ?? [])['bcc'][0]['addr'] ?? ''], $g->list($a, 'Entw&APw-rfe', 1, 9, 'all', '')['items']));
        self::assertSame(['Nicht zugestellt: Groß'], array_column($g->list($a, 'INBOX', 1, 9, 'all', '')['items'], 'subject'));
    }

    private function account(Member $owner): MailAccount
    {
        $a = new MailAccount($owner, MailAccount::PROTECTED, 'Büro', 'anna@firma.example', 'Anna');
        $a->setServer('127.0.0.1', 1, 'none', '127.0.0.1', 1, 'none', 'anna');
        $a->setPassword('geheim');
        $this->em()->persist($a);
        $this->em()->flush();

        return $a;
    }

    /** As in production, except that the mail server may be on this machine */
    private function mail(): MailService
    {
        $c = static::getContainer();

        return new MailService($this->em(), $c->get(ImapGateway::class), $c->get(DemoGateway::class), new NetGuard(true, 'test'), 'test', $c->get(\App\Install\InstallState::class), $c->get('translator'), $c->get(\App\Service\Quota::class));
    }

    /** @return array{rcpt: list<string>, data: string} what reaches the mail server */
    private function retry(MailAccount $a, string $imap = '127.0.0.1'): array
    {
        return $this->serve(function (int $port) use ($a, $imap): void {
            $a->setServer($imap, 1, 'none', '127.0.0.1', $port, 'none', 'anna');
            $this->em()->flush();
            static::getContainer()->get(DemoGateway::class)->reset($a);
            // Works even if the mailbox is unreachable: the mail has been sent and must not go out again
            self::assertSame(1, $this->mail()->retryOutbox());
        });
    }

    /**
     * @param \Closure(int): void $do receives the port of the small mail server
     *
     * @return array{rcpt: list<string>, data: string} what arrived there
     */
    private function serve(\Closure $do, string ...$args): array
    {
        $p = proc_open([\PHP_BINARY, __DIR__.'/../Support/smtp-server.php', ...$args], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        try {
            $do((int) fgets($pipes[1]));
            // The connection closes only when the transport is garbage collected
            gc_collect_cycles();

            return json_decode((string) stream_get_contents($pipes[1]), true);
        } finally {
            fclose($pipes[1]);
            proc_terminate($p);
            proc_close($p);
        }
    }
}
