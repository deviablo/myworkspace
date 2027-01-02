<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Service\Backup;
use App\System\Database;
use App\System\Files;
use App\System\Gate;
use App\System\Machine;
use App\System\Restore;
use App\System\Vault;

final class BackupTest extends WorkspaceTestCase
{
    /** The backup runs before anything that reads foreign content, and a failing step does not stop the others */
    public function testNightlyBackupDependsOnNothingForeign(): void
    {
        $c = static::getContainer();
        $cron = $c->get(\App\Cron\CronRunner::class);
        foreach (glob($c->get(InstallState::class)->backupDir().'/*') ?: [] as $f) {
            @unlink($f);
        }
        // A step after which Doctrine accepts nothing more
        (new \ReflectionMethod($cron, 'step'))->invoke($cron, 'test', function (): void {
            $this->em()->persist(new \App\Entity\Subscription($this->em()->getRepository(Member::class)->findOneBy([]) ?? throw new \LogicException(), str_repeat('x', 2000), 'x', '#000000'));
            $this->em()->flush();
        });
        self::assertTrue($this->em()->isOpen());
        $tasks = $cron->tick(new \DateTimeImmutable('tomorrow 03:00'))['tasks'];
        self::assertContains('backup', $tasks);
        self::assertLessThan(array_search('mail', $tasks, true), array_search('backup', $tasks, true));
    }

    private Member $anna;

    protected function setUp(): void
    {
        parent::setUp();
        Machine::$wait = 0;
        $this->clean();
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($this->anna);
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        $data = static::getContainer()->get(InstallState::class)->paths->data;
        foreach (['work', 'backups', 'result.json'] as $x) {
            Files::remove($data.'/'.$x);
        }
    }


    /** The machine does the rest, here without a separate web server request */
    private function machine(): void
    {
        $p = static::getContainer()->get(InstallState::class)->paths;
        $m = new Machine($p, Database::url($this->em()->getConnection()), static function (): void {});
        for ($i = 0; null !== Machine::job($p); ++$i) {
            self::assertLessThan(200, $i);
            $m->tick(microtime(true) + 5);
        }
    }

    /** @param array<string, mixed> $b */
    private function until(string $url, array $b = []): array
    {
        for ($i = 0; $i < 100; ++$i) {
            $r = $this->ok('POST', $url, $b);
            if ($r['done']) {
                return $r;
            }
        }
        self::fail($url);
    }

    public function testEveryNightInPieces(): void
    {
        $b = static::getContainer()->get(Backup::class);
        $now = new \DateTimeImmutable('today 01:59');
        self::assertFalse($b->due($now), 'Not before 2 am');
        self::assertTrue($b->due($now = $now->modify('+1 minute')));
        for ($n = 0; !$b->night(0.0); ++$n) {
            self::assertTrue($b->due($now), 'What was started goes on');
            self::assertLessThan(300, $n);
            self::assertSame([], $b->store->list(), 'Half backups do not count');
        }
        self::assertGreaterThan(20, $n);
        self::assertCount(1, $b->store->list());
        self::assertFalse($b->due(new \DateTimeImmutable('today 23:59')));
        self::assertTrue($b->due(new \DateTimeImmutable('tomorrow 02:00')));
        self::assertSame('night', $this->ok('GET', '/api/admin/system')['backups'][0]['kind']);
    }

    public function testFailureIsShown(): void
    {
        $dir = static::getContainer()->get(InstallState::class)->paths->backups();
        file_put_contents($dir, 'kein Ordner');
        self::assertFalse(static::getContainer()->get(Backup::class)->night(microtime(true) + 5));
        self::assertStringContainsString('nichts speichern', (string) $this->ok('GET', '/api/admin/status')['backupFailed']);
        unlink($dir);
        self::assertTrue(static::getContainer()->get(Backup::class)->night(microtime(true) + 5));
        self::assertNull($this->ok('GET', '/api/admin/status')['backupFailed']);
    }

    public function testKeepsThirtyNights(): void
    {
        $b = static::getContainer()->get(Backup::class);
        $dir = Files::dir($b->store->file('') ?? static::getContainer()->get(InstallState::class)->paths->backups());
        for ($i = 0; $i < 35; ++$i) {
            touch($dir.'/'.gmdate('Ymd-His', time() - $i * 86400).'-aaaa-night.wsb');
        }
        touch($dir.'/'.gmdate('Ymd-His', time() - 40 * 86400).'-aaaa-safety.wsb');
        touch($dir.'/'.gmdate('Ymd-His', time() - 40 * 86400).'-bbbb-update.wsb');
        $keep = gmdate('Ymd-His', time() - 40 * 86400).'-bbbb-update';
        $b->store->prune([$keep]);
        self::assertCount(31, $b->store->list());
        self::assertNotNull($b->store->file($keep), 'Still needed for the way back');
    }

    public function testNeedsConfirmation(): void
    {
        foreach (['/export', '/restore', '/restore/start', '/update/fetch', '/update/install', '/update/back'] as $u) {
            $this->refused(403, 'POST', '/api/admin/system'.$u, ['password' => 'ein langes passwort'], 'bestätige');
        }
        $this->refused(403, 'PUT', '/api/admin/system/upload/'.str_repeat('a', 32).'?at=0', [], 'bestätige');
        foreach (['000000', '', ['x']] as $bad) {
            $this->refused(422, 'POST', '/api/account/confirm', ['code' => $bad], 'Code');
        }
        $this->refused(422, 'POST', '/api/account/confirm', ['passkey' => ['id' => 'x']]);
        self::assertFalse($this->ok('GET', '/api/account/confirm')['valid']);
        $this->confirm();
        self::assertTrue($this->ok('GET', '/api/account/confirm')['valid']);
        $this->refused(422, 'POST', '/api/admin/system/export', ['password' => 'zu kurz'], '12 Zeichen');
        for ($i = 0; $i < 5; ++$i) {
            $this->refused(422, 'POST', '/api/account/confirm', ['code' => '000000']);
        }
        $this->refused(422, 'POST', '/api/account/confirm', ['code' => $this->code()], 'Zu viele');
    }

    public function testDownloadAndRestoreFromFile(): void
    {
        $this->ok('POST', '/api/notes', ['title' => 'Wichtig']);
        $this->confirm();
        $id = $this->ok('POST', '/api/admin/system/export', ['password' => 'ein langes passwort'])['id'];
        $this->until('/api/admin/system/export/step');
        $this->client->request('GET', '/api/admin/system/export/'.$id);
        self::assertResponseIsSuccessful();
        $data = (string) file_get_contents($this->client->getResponse()->getFile()->getPathname());
        self::assertSame(Vault::PASSWORD, \ord($data[6]));
        self::assertStringNotContainsString('Wichtig', $data);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(WorkspaceSettings::class, 1)?->getBackupDownloadedAt());

        foreach ($this->ok('GET', '/api/notes') as $n) {
            $this->ok('DELETE', '/api/notes/'.$n['id']);
        }
        $up = bin2hex(random_bytes(16));
        $at = 0;
        foreach (str_split($data, 7000) as $part) {
            $at = $this->raw('/api/admin/system/upload/'.$up.'?at='.$at, $part);
        }
        self::assertSame(\strlen($data), $at);
        self::assertSame($at, $this->raw('/api/admin/system/upload/'.$up.'?at=0', 'doppelt'), 'A repeated piece changes nothing');
        $this->refused(422, 'POST', '/api/admin/system/restore', ['upload' => $up, 'password' => 'falsch falsch falsch'], 'passt nicht');
        $this->refused(422, 'POST', '/api/admin/system/restore/start', [], 'nicht mehr da');
        $pick = $this->ok('POST', '/api/admin/system/restore', ['upload' => $up, 'password' => 'ein langes passwort'])['pick'];
        self::assertArrayHasKey('created', $this->until('/api/admin/system/restore/step'));
        $this->refused(422, 'POST', '/api/admin/system/restore/start', ['pick' => str_repeat('0', 32)], 'nicht mehr da');
        $this->ok('POST', '/api/admin/system/restore/start', ['pick' => $pick]);
        $this->machine();
        $res = Files::json(static::getContainer()->get(InstallState::class)->paths->data.'/result.json');
        self::assertTrue($res['ok'] ?? false, (string) json_encode($res));

        $this->client->getCookieJar()->clear();
        $this->client->loginUser($this->em()->find(Member::class, $this->anna->getId()) ?? throw new \LogicException());
        self::assertSame(['Wichtig'], array_column($this->ok('GET', '/api/notes'), 'title'));
        $safety = $this->ok('GET', '/api/admin/system')['backups'][0];
        self::assertSame('safety', $safety['kind']);
        $this->confirm();
        $pick = $this->ok('POST', '/api/admin/system/restore', ['id' => $safety['id']])['pick'];
        $this->until('/api/admin/system/restore/step');
        $this->ok('POST', '/api/admin/system/restore/start', ['pick' => $pick]);
        $this->machine();
        self::assertSame([], array_column($this->em()->createQuery('SELECT n.title FROM '.\App\Entity\Note::class.' n WHERE n.deletedAt IS NULL')->getArrayResult(), 'title'));
    }

    private function raw(string $url, string $data): int
    {
        $this->client->request('PUT', $url, server: ['HTTP_X_WORKSPACE' => '1', 'CONTENT_TYPE' => 'application/octet-stream'], content: $data);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['at'];
    }

    /** After a dropout the browser sends the same chunk again while the first is still being written */
    public function testRepeatedPieceIsWrittenOnce(): void
    {
        $dir = sys_get_temp_dir().'/ws-stueck-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $code = 'require $argv[1]; $b = (new ReflectionClass(App\\Service\\Backup::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty($b, "state"))->setValue($b, new App\\Install\\InstallState($argv[2], "prod"));
            $b->receive(str_repeat("a", 32), 0, "anfang"); while (microtime(true) < (float) $argv[3]) {} $b->receive(str_repeat("a", 32), 6, str_repeat("y", 1 << 20));';
        try {
            $go = (string) (microtime(true) + .6);
            $all = [];
            for ($i = 0; $i < 6; ++$i) {
                $all[] = proc_open([\PHP_BINARY, '-r', $code, \dirname(__DIR__, 2).'/vendor/autoload.php', $dir, $go], [2 => ['file', $dir.'/fehler', 'a']], $pipes);
            }
            array_map(static fn ($p) => \is_resource($p) ? proc_close($p) : 1, $all);
            self::assertSame('', (string) file_get_contents($dir.'/fehler'));
            $f = glob($dir.'/{,*/,*/*/}upload-*', \GLOB_BRACE) ?: [];
            self::assertCount(1, $f);
            self::assertSame(hash('sha256', 'anfang'.str_repeat('y', 1 << 20)), hash_file('sha256', $f[0]));
        } finally {
            \App\System\Files::remove($dir);
        }
    }

    public function testNewerBackupsAreRefused(): void
    {
        self::assertTrue(Restore::fits(['migrations' => []], \dirname(__DIR__, 2)));
        self::assertFalse(Restore::fits(['migrations' => ['DoctrineMigrations\\Version20990101000000']], \dirname(__DIR__, 2)));
    }

    public function testWaitingPageHasTexts(): void
    {
        $t = require \dirname(__DIR__, 2).'/translations/system.php';
        self::assertSame(array_keys($t['de']), array_keys($t['en']));
        self::assertTrue(method_exists(Gate::class, 'pass'));
    }
}
