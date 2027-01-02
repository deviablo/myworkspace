<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\MailAccount;
use App\Mail\ImapGateway;
use App\Mail\Threads;
use App\Security\NetGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Against a small quirky mail server (tests/Support/imap-server.php), so that not only the demo mailbox works */
final class ImapGatewayTest extends KernelTestCase
{
    /** @var resource */
    private $proc;
    /** @var array<int, resource> */
    private array $pipes = [];
    private ImapGateway $g;
    private MailAccount $a;

    private function start(string ...$can): void
    {
        self::bootKernel();
        $p = proc_open([\PHP_BINARY, __DIR__.'/../Support/imap-server.php', ...$can], [1 => ['pipe', 'w']], $this->pipes);
        self::assertIsResource($p);
        $this->proc = $p;
        $this->g = new ImapGateway(new NetGuard(true, 'test'));
        $this->a = new MailAccount(null, MailAccount::SHARED, 'Info', 'info@firma.example', 'Firma');
        $this->a->setServer('127.0.0.1', (int) fgets($this->pipes[1]), 'none', '127.0.0.1', 25, 'none', 'info');
        $this->a->setPassword('geheim');
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->proc)) {
            proc_terminate($this->proc);
        }
        parent::tearDown();
    }

    /** @return list<string> the commands the server received */
    private function log(): array
    {
        unset($this->g);
        gc_collect_cycles();
        $l = json_decode((string) stream_get_contents($this->pipes[1]), true);
        proc_close($this->proc);

        return $l;
    }

    /** @return iterable<string, list<string>> */
    public static function servers(): iterable
    {
        yield 'alt' => [];
        yield 'neu' => ['move', 'utf8'];
    }

    #[DataProvider('servers')]
    public function testListIsNewestFirstAndLeavesMailsUnread(string ...$can): void
    {
        $this->start(...$can);
        $r = $this->g->list($this->a, 'INBOX', 1, 50, 'all', '');
        self::assertSame([3, 4, 2, 1], array_column($r['items'], 'uid'));
        self::assertSame([false, false, false, true], array_column($r['items'], 'seen'));
        self::assertSame(['Re: Anfrage', 'Böse', 'Rückfrage', 'Anfrage'], array_column($r['items'], 'subject'));
        $t = Threads::group($r['items'])[0];
        self::assertSame([3, [3, 1]], [$t['uid'], $t['uids']]);
        $page = $this->g->list($this->a, 'INBOX', 1, 2, 'all', '');
        self::assertSame([[3, 4], 4], [array_column($page['items'], 'uid'), $page['total']]);
        self::assertCount(3, $this->g->list($this->a, 'INBOX', 1, 50, 'unread', '')['items']);
        self::assertSame(3, $this->g->unreadInbox($this->a));
        self::assertSame([], $this->g->list($this->a, 'Gibt es nicht', 1, 50, 'all', '')['items']);
        self::assertSame([], array_values(array_filter($this->log(), static fn (string $c) => str_contains($c, 'STORE'))), 'Looking at the list changes nothing');
    }

    #[DataProvider('servers')]
    public function testFoldersWithUmlauts(string ...$can): void
    {
        $this->start(...$can);
        $f = array_column($this->g->folders($this->a), null, 'path');
        self::assertSame(['Entwürfe', 'dr'], [$f['Entw&APw-rfe']['name'], $f['Entw&APw-rfe']['special']]);
        self::assertSame('tr', $f['Gel&APY-schte Elemente']['special']);
        self::assertSame(['Aufträge', ''], [$f['Auftr&AOQ-ge']['name'], $f['Auftr&AOQ-ge']['special']]);
        $new = $this->g->child($this->a, 'Auftr&AOQ-ge', 'Für/Köln');
        self::assertSame('Auftr&AOQ-ge/F&APw-r K&APY-ln', $new);
        $this->g->createFolder($this->a, $new);
        $this->g->append($this->a, 'Entw&APw-rfe', "Subject: x\r\nMessage-ID: <d@x>\r\n\r\nText", true);
        self::assertSame('d@x', $this->g->list($this->a, 'Entw&APw-rfe', 1, 5, 'all', '')['items'][0]['messageId']);
        $this->g->renameFolder($this->a, $new, 'Auftr&AOQ-ge/Neu');
        self::assertContains('Auftr&AOQ-ge/Neu', array_column($this->g->folders($this->a), 'path'));
        $this->g->deleteFolder($this->a, 'Auftr&AOQ-ge/Neu');
        self::assertNotContains('Auftr&AOQ-ge/Neu', array_column($this->g->folders($this->a), 'path'));
    }

    public function testFolderNamesCannotCarryCommands(): void
    {
        $this->start();
        foreach (["Neu\rA1 DELETE INBOX", "Neu\r\nA1 DELETE INBOX", "Neu\0"] as $bad) {
            foreach ([fn () => $this->g->createFolder($this->a, $bad), fn () => $this->g->renameFolder($this->a, 'Archive', $bad), fn () => $this->g->deleteFolder($this->a, $bad),
                fn () => $this->g->move($this->a, 'INBOX', [1], $bad), fn () => $this->g->append($this->a, $bad, 'x', true)] as $do) {
                try {
                    $do();
                    self::fail('Must be refused: '.addcslashes($bad, "\0..\37"));
                } catch (\RuntimeException $e) {
                    self::assertSame('mail.failed', $e->getMessage());
                }
            }
            self::assertSame([], $this->g->list($this->a, $bad, 1, 5, 'all', '')['items']);
        }
        self::assertSame([], array_values(array_filter($this->log(), static fn (string $c) => str_contains($c, 'Neu') || str_starts_with($c, 'DELETE'))));
    }

    #[DataProvider('servers')]
    public function testMovingSurvivesMissingMails(string ...$can): void
    {
        $this->start(...$can);
        self::assertEqualsCanonicalizing([2, 3], $this->g->move($this->a, 'INBOX', [1, 3, 99], 'Archive'));
        self::assertSame([], $this->g->exist($this->a, 'INBOX', [1, 3]));
        self::assertSame(['Re: Anfrage', 'Anfrage', 'Alt'], array_column($this->g->list($this->a, 'Archive', 1, 50, 'all', '')['items'], 'subject'));
        self::assertNull($this->g->message($this->a, 'INBOX', 1, true));
        self::assertSame([], $this->g->move($this->a, 'INBOX', [1], 'Archive'));
        $this->g->setSeen($this->a, 'INBOX', [1, 2], true);
        $this->g->delete($this->a, 'INBOX', [1, 4]);
        self::assertSame([[2, true]], array_map(static fn (array $m) => [$m['uid'], $m['seen']], $this->g->list($this->a, 'INBOX', 1, 50, 'all', '')['items']));
    }

    #[DataProvider('servers')]
    public function testMovingToAMissingFolderChangesNothing(string ...$can): void
    {
        $this->start(...$can);
        try {
            $this->g->move($this->a, 'INBOX', [1], 'Fehlt');
            self::fail('The folder is missing');
        } catch (\Throwable) {
        }
        self::assertSame([1], $this->g->exist($this->a, 'INBOX', [1]));
    }

    #[DataProvider('servers')]
    public function testSearching(string ...$can): void
    {
        $this->start(...$can);
        self::assertSame([2], array_column($this->g->list($this->a, 'INBOX', 1, 50, 'all', 'Größe')['items'], 'uid'));
        self::assertSame(['Rückfrage'], array_column($this->g->findBySubject($this->a, 'INBOX', 'rückfrage'), 'subject'));
        self::assertSame(3, ($this->g->findById($this->a, 'INBOX', 'a2@x') ?? [])['uid']);
        self::assertSame(4, ($this->g->findById($this->a, 'INBOX', 'c NOT KEYWORD x') ?? [])['uid'] ?? null);
        self::assertNull($this->g->findById($this->a, 'INBOX', 'a'));
        self::assertSame(['items' => [], 'max' => 4], $this->g->inboxSince($this->a, null));
        self::assertSame([[], 4], array_values($this->g->inboxSince($this->a, 4)));
        self::assertSame([3, 4], array_column($this->g->inboxSince($this->a, 2)['items'], 'uid'));
    }

    #[DataProvider('servers')]
    public function testReading(string ...$can): void
    {
        $this->start(...$can);
        $m = $this->g->message($this->a, 'INBOX', 2, false) ?? [];
        self::assertSame(['Rückfrage', 'Größe?', 'kunde@x.example'], [$m['subject'], trim($m['text']), $m['fromAddr']]);
        self::assertFalse($this->g->list($this->a, 'INBOX', 1, 50, 'all', 'Größe')['items'][0]['seen'], 'only looked at');
        $this->g->message($this->a, 'INBOX', 2, true);
        self::assertTrue($this->g->list($this->a, 'INBOX', 1, 50, 'all', 'Größe')['items'][0]['seen']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'falsches Passwort' => ['NO [AUTHENTICATIONFAILED] Authentication failed.', 'mail.test_answer', '[AUTHENTICATIONFAILED] Authentication failed.'];
        yield 'IMAP ausgeschaltet' => ['NO [ALERT] IMAP access disabled for this login', 'mail.test_answer', '[ALERT] IMAP access disabled for this login'];
        yield 'Befehl wiederholt' => ['BAD LOGIN "info" "geheim"', 'mail.test_answer', 'LOGIN "info" "…"'];
        yield 'aufgelegt' => ['', 'mail.test_dropped', ''];
    }

    #[DataProvider('refusals')]
    public function testSaysWhyTheProviderRefuses(string $reply, string $key, string $why): void
    {
        $this->start('login='.$reply);
        $r = @$this->g->test($this->a);
        self::assertSame([$key, $why], [$r?->getMessage(), $r?->why]);
    }

    public function testNoReasonWhenTheLoginWorks(): void
    {
        $this->start();
        self::assertNull($this->g->test($this->a));
    }
}
