<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\Note;
use App\Service\Updates;
use App\System\Backups;
use App\System\Database;
use App\System\Dump;
use App\System\Files;
use App\System\Machine;
use App\System\Package;
use App\System\Paths;
use App\System\Restore;
use App\System\Vault;
use App\System\Zip;
use App\Tests\Support\Site;

final class SystemTest extends WorkspaceTestCase
{
    private Site $site;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Machine::$wait = 0;
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->em()->persist(new Note($anna, 'Grüße „Ümläut“ 🎉'));
        $this->em()->flush();
        $this->url = Database::url($this->em()->getConnection());
        $this->site = new Site($this->url);
        $this->em()->getConnection()->executeStatement("INSERT INTO sessions VALUES ('abc', X'00ff10', 100, 5)");
        $this->em()->getConnection()->close();
    }

    protected function tearDown(): void
    {
        $db = $this->site->db();
        $db->pdo->exec('DROP TABLE IF EXISTS extras');
        if ($db->rows("SHOW COLUMNS FROM members LIKE 'extra'")) {
            $db->pdo->exec('ALTER TABLE members DROP extra');
        }
        $db->run('DELETE FROM doctrine_migration_versions WHERE version LIKE ?', ['%20270101000000']);
        $this->site->remove();
        parent::tearDown();
    }

    private function update(): void { Machine::start($this->site->paths(), 'update', ['target' => '1.1.0']); }

    public function testUpdateAndBack(): void
    {
        $before = $this->site->print();
        $this->update();
        self::assertFalse(Machine::paused($this->site->paths()), 'While the new version only warms up, everyone keeps working');
        $this->site->finish();
        self::assertSame([true, 'update', '1.1.0'], [$this->site->result()['ok'], $this->site->result()['kind'], $this->site->result()['version']]);
        self::assertSame(['1.1.0', '1.1.0', 'einstieg 1.1.0'], [$this->site->current(), trim((string) file_get_contents($this->site->base.'/data/version')), file_get_contents($this->site->base.'/public/index.php')]);
        self::assertCount(1, $this->site->db()->rows('SELECT * FROM extras RIGHT JOIN members ON 1'));
        self::assertCount(1, $this->site->db()->rows('SELECT * FROM sessions'), 'Nobody is signed out');

        $db = $this->site->db();
        $db->run("UPDATE members SET name = 'Später'");
        Files::put($this->site->base.'/data/avatars/2.jpg', 'spaeter');
        $prev = Files::json($this->site->base.'/data/previous.json');
        self::assertSame('1.0.0', $prev['version'] ?? null);
        $store = new Backups($this->site->paths('1.1.0'));
        $file = (string) $store->file((string) $prev['backup']);
        Machine::start($this->site->paths('1.1.0'), 'back', ['target' => '1.0.0', 'source' => $file, 'key' => base64_encode(Vault::key((string) file_get_contents($file, false, null, 0, 31), $store->secret()))]);
        $this->site->finish();
        self::assertTrue($this->site->result()['ok']);
        self::assertSame(['1.0.0', 'einstieg 1.0.0'], [$this->site->current(), file_get_contents($this->site->base.'/public/index.php')]);
        self::assertSame([], $this->site->db()->rows('SELECT * FROM sessions'), 'Afterwards everyone signs in again');
        self::assertSame($this->without($before), $this->without($this->site->print()));
        self::assertNull(Files::json($this->site->base.'/data/previous.json'));
    }

    /** Fingerprint without sessions */
    private function without(string $print): string
    {
        return (string) json_encode(array_diff_key(json_decode($print, true), array_flip(Database::SESSIONS)));
    }

    public function testEveryFailureBringsTheOldStateBack(): void
    {
        $before = $this->site->print();
        $cases = [
            'migrate' => function (Database $db): void { throw new \RuntimeException('Absicht'); },
            'halb' => function (Database $db): void {
                $this->site->newColumn($db);
                $db->run('DELETE FROM notes');
                throw new \RuntimeException('Absicht');
            },
        ];
        foreach ($cases as $name => $fail) {
            $this->site->migrate = $fail;
            $this->update();
            $this->site->finish();
            self::assertFalse($this->site->result()['ok'], $name);
            self::assertSame($before, $this->site->print(), $name);
            self::assertSame(['1.0.0', 'einstieg 1.0.0'], [$this->site->current(), file_get_contents($this->site->base.'/public/index.php')], $name);
        }
        $this->site->migrate = null;
        $this->site->check = static function (): void { throw new \RuntimeException('system.crashed'); };
        $this->update();
        $this->site->finish();
        self::assertSame([false, 'system.crashed'], [$this->site->result()['ok'], $this->site->result()['error']]);
        self::assertSame([$before, '1.0.0'], [$this->site->print(), $this->site->current()]);

        // Silent crash in each step of the new version: the next request notices
        $this->site->check = null;
        foreach (['warm', 'migrate', 'check'] as $step) {
            $this->update();
            for ($i = 0; (Machine::job($this->site->paths())['step'] ?? $step) !== $step && $i < 500; ++$i) {
                $this->site->call();
            }
            self::assertSame('1.1.0', Machine::job($this->site->paths())['engine'] ?? null, $step);
            if ('migrate' === $step) {
                $this->site->newColumn($this->site->db());
            }
            $this->site->call(5, true);
            $this->site->finish();
            self::assertSame([false, 'system.crashed'], [$this->site->result()['ok'], $this->site->result()['error']], $step);
            self::assertSame([$before, '1.0.0'], [$this->site->print(), $this->site->current()], $step);
        }
    }

    /** Each request has hardly any time and sometimes forgets how far it got */
    public function testManyTinyInterruptedCalls(): void
    {
        $this->bulk(300);
        $before = $this->site->print();
        $job = Machine::file($this->site->paths());
        foreach (['ok' => null, 'fehler' => static function (): void { throw new \RuntimeException('Absicht'); }] as $name => $check) {
            $this->site->check = $check;
            $this->update();
            for ($n = 0; is_file($job); ++$n) {
                self::assertLessThan(5000, $n);
                $old = (string) file_get_contents($job);
                $this->site->call(0.0);
                if (0 === $n % 3 && is_file($job) && !\in_array(json_decode($old, true)['step'], Machine::KERNEL, true)) {
                    file_put_contents($job, $old);
                    $this->site->call(0.0);
                }
            }
            if ('fehler' === $name) {
                self::assertSame([$before, '1.0.0'], [$this->site->print(), $this->site->current()]);
            } else {
                self::assertTrue($this->site->result()['ok']);
                self::assertCount(300, $this->site->db()->rows("SELECT id FROM notes WHERE title LIKE 'Notiz%'"));
                $this->tidy();
                Files::put($this->site->base.'/current', '1.0.0');
                Files::put($this->site->base.'/data/version', '1.0.0');
                Files::put($this->site->base.'/public/index.php', 'einstieg 1.0.0');
                self::assertSame($before, $this->site->print());
            }
        }
    }

    private function tidy(): void
    {
        $db = $this->site->db();
        $db->pdo->exec('DROP TABLE extras');
        $db->pdo->exec('ALTER TABLE members DROP extra');
        $db->run('DELETE FROM doctrine_migration_versions WHERE version LIKE ?', ['%20270101000000']);
    }

    private function bulk(int $n, int $size = 3000): void
    {
        $db = $this->site->db();
        $cols = $db->column("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'notes' AND column_name NOT IN ('id', 'title', 'body') ORDER BY ordinal_position");
        for ($i = 0; $i < $n; ++$i) {
            $db->run('INSERT INTO notes (title, body, '.implode(',', $cols).') SELECT ?, ?, '.implode(',', $cols).' FROM notes ORDER BY id LIMIT 1', ['Notiz '.$i, bin2hex(random_bytes(intdiv($size, 2)))]);
        }
    }

    /** Large database, one 9 MB value and little memory: a separate process with the limits of a small web space */
    public function testBigDatabaseInLittleMemory(): void
    {
        $this->bulk(60, 1_000_000);
        $this->bulk(1, 9_000_000);
        $before = $this->site->print();
        $job = $this->site->base.'/klein.php';
        $file = (new Backups($this->site->paths()))->name('night');
        Files::dir(\dirname($file));
        file_put_contents($job, '<?php ini_set("memory_limit", "48M"); set_time_limit(30); require '.var_export(\dirname(__DIR__, 2).'/vendor/autoload.php', true).';
            use App\System\{Paths, Database, Dump, Restore, Vault}; [$x, $base, $url, $file] = $argv;
            $p = Paths::of($base."/versions/1.0.0"); $db = new Database($url, $p->program); $key = str_repeat("k", 32); $n = 0;
            $d = new Dump($db, $p); $s = $d->start($file, Vault::header(Vault::SERVER), true); while (!$d->step($s, $key, microtime(true) + .5)) { ++$n; $s = json_decode(json_encode($s), true); }
            $r = new Restore($db, $p); $s = $r->start($file, true); while (!$r->check($s, $key, microtime(true) + .5)) {} $db->run("DELETE FROM notes");
            while (!$r->load($s, $key, microtime(true) + .5)) { ++$n; $s = json_decode(json_encode($s), true); } echo json_encode([$n, memory_get_peak_usage(true)]);');
        exec(\PHP_BINARY.' '.implode(' ', array_map('escapeshellarg', [$job, $this->site->base, $this->url, $file])).' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        [$calls, $memory] = json_decode($out[0], true);
        self::assertGreaterThan(1, $calls);
        self::assertLessThan(48_000_000, $memory);
        self::assertSame($before, $this->site->print());
    }

    public function testNoDanglingReferences(): void
    {
        $this->bulk(50);
        $p = $this->site->paths();
        $db = $this->site->db();
        $key = str_repeat('k', 32);
        $d = new Dump($db, $p);
        $s = $d->start($f = $this->site->base.'/x.wsb', Vault::header(Vault::SERVER));
        while (!$d->step($s, $key, 0.0)) {
            // Once the members are backed up, one is added who writes a note
            if ('members' === ($s['manifest']['tables'][$s['table'] - 1] ?? '') && null === $s['after'] && !$db->rows("SELECT id FROM members WHERE login = 'neu'")) {
                $c = implode(',', $db->column("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'members' AND column_name NOT IN ('id', 'login')"));
                $db->run("INSERT INTO members (login, $c) SELECT 'neu', $c FROM members LIMIT 1");
                $db->run("UPDATE notes SET owner_id = (SELECT id FROM members WHERE login = 'neu') WHERE title = 'Notiz 3'");
            }
        }
        $r = new Restore($db, $p);
        $s = $r->start($f);
        while (!$r->check($s, $key, 0.0)) {
        }
        while (!$r->load($s, $key, 0.0)) {
        }
        self::assertSame([['1']], $db->rows('SELECT COUNT(*) FROM members'));
        self::assertSame([['49']], $db->rows("SELECT COUNT(*) FROM notes WHERE title LIKE 'Notiz%'"));
        self::assertSame([['0']], $db->rows('SELECT COUNT(*) FROM notes n LEFT JOIN members m ON m.id = n.owner_id WHERE m.id IS NULL'));
    }

    public function testDamagedBackupsAreRefusedBeforeAnythingChanges(): void
    {
        $p = $this->site->paths();
        $db = $this->site->db();
        $head = Vault::header(Vault::PASSWORD);
        $key = Vault::key($head, 'ein langes passwort');
        $d = new Dump($db, $p);
        $s = $d->start($f = $this->site->base.'/x.wsb', $head);
        while (!$d->step($s, $key, microtime(true) + 5)) {
        }
        $raw = (string) file_get_contents($f);
        self::assertStringNotContainsString('anna', $raw);
        $try = function (string $data, string $key) use ($f, $p): string {
            file_put_contents($f, $data);
            $r = new Restore(null, $p);
            try {
                $s = $r->start($f);
                while (!$r->check($s, $key, microtime(true) + 5)) {
                }

                return 'ok';
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                return $e->getMessage();
            }
        };
        self::assertSame('ok', $try($raw, $key));
        self::assertSame('backup.wrong_password', $try($raw, Vault::key($head, 'falsches passwort')));
        self::assertSame('backup.damaged', $try(substr($raw, 0, -40), $key));
        self::assertSame('backup.damaged', $try($raw.'x', $key));
        self::assertSame('backup.unreadable', $try('PK'.$raw, $key));
        for ($i = 0; $i < 25; ++$i) {
            $x = $raw;
            $at = random_int(0, \strlen($raw) - 1);
            $x[$at] = \chr(\ord($x[$at]) ^ 1);
            self::assertNotSame('ok', $try($x, $key), "Position $at");
        }
        $v = Vault::read($this->put($raw, $f), $key);
        $last = 31;
        while (null !== $n = $v->next()) {
            'E' === $n[0] || $last = $v->offset;
        }
        self::assertSame('backup.damaged', $try(substr($raw, 0, $last), $key));
    }

    private function put(string $data, string $f): string
    {
        file_put_contents($f, $data);

        return $f;
    }

    public function testCraftedBackupsCannotRunSqlOrEscape(): void
    {
        $key = str_repeat('k', 32);
        $good = 'CREATE TABLE `notes` (`id` int(11) NOT NULL) ENGINE=InnoDB';
        $m = ['M', json_encode(['format' => 1, 'version' => '1.0.0', 'created' => 'x', 'migrations' => [], 'tables' => []])];
        $t = static fn (string $n, string $sql) => ['T', json_encode(['name' => $n, 'create' => $sql, 'columns' => ['id'], 'binary' => []])];
        foreach ([
            $t('notes', $good."; DROP TABLE members"), $t('notes', "CREATE TABLE `notes` (\n `a` int\n) ENGINE=InnoDB SELECT * FROM members"), $t('notes', "CREATE TABLE `notes` (\n `a` int\n) ENGINE=FEDERATED"),
            $t('notes', "CREATE TABLE `notes` (\n `a` int\n) ENGINE=InnoDB DATA DIRECTORY='/tmp'"), $t('members` x', "CREATE TABLE `members` x` (\n `a` int\n) ENGINE=InnoDB"), $t('notes', 'DROP TABLE members'),
            ['F', json_encode(['path' => '../versions/1.0.0/public/index.php', 'at' => 0, 'end' => true])."\n<?php"], ['F', json_encode(['path' => 'avatars/../../x', 'at' => 0, 'end' => true])."\nx"], ['F', json_encode(['path' => 'keys/app.key', 'at' => 0, 'end' => true])."\nx"],
            ['F', json_encode(['path' => 'avatars/.htaccess', 'at' => 0, 'end' => true])."\nx"], ['K', json_encode(['name' => '../../x', 'data' => 'eA=='])], ['X', ''],
        ] as $i => $bad) {
            $o = Vault::create($f = $this->site->base.'/x.wsb', Vault::header(Vault::SERVER));
            $v = Vault::append($f, $key, 0, $o);
            $v->add('M', (string) $m[1]);
            $v->add($bad[0], (string) $bad[1]);
            $v->flush();
            $r = new Restore(null, $this->site->paths());
            $s = $r->start($f);
            try {
                $r->check($s, $key, microtime(true) + 5);
                self::fail('Let through: '.$i);
            } catch (\RuntimeException $e) {
                self::assertSame('backup.damaged', $e->getMessage(), (string) $i);
            }
        }
    }

    public function testPackagesMustBeComplete(): void
    {
        $file = $this->site->package('1.2.0');
        $why = static function (string $f, string $current = '1.0.0'): string {
            try {
                Package::open($f)->check($current);

                return 'ok';
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }
        };
        self::assertSame('ok', $why($file));
        self::assertSame('update.not_newer', $why($file, '1.2.0'));
        self::assertSame('update.not_newer', $why($file, '1.10.0'));
        // Same version: the higher build replaces the lower one and the package without a build, never the other way round
        $build = $this->site->package('1.2.0-413');
        foreach (['1.2.0' => 'ok', '1.2.0-412' => 'ok', '1.2.0-99' => 'ok', '1.1.9-900' => 'ok', '1.2.0-413' => 'update.not_newer', '1.2.0-414' => 'update.not_newer', '1.2.0-1000' => 'update.not_newer', '1.2.1-5' => 'update.not_newer'] as $now => $want) {
            self::assertSame($want, $why($build, $now), $now);
        }
        self::assertSame('update.not_newer', $why($file, '1.2.0-413'));
        self::assertSame(['1.2.0 (413)', '1.2.0', '1.0.0-dev.3', ''], array_map(Paths::label(...), ['1.2.0-413', '1.2.0', '1.0.0-dev.3', '']));
        $raw = (string) file_get_contents($file);
        for ($i = 0; $i < 20; ++$i) {
            $x = $raw;
            $at = random_int(0, \strlen($raw) - 1);
            $x[$at] = \chr(\ord($x[$at]) ^ 1);
            self::assertNotSame('ok', $why($this->put($x, $this->site->base.'/y.zip')), "Position $at");
        }
        self::assertSame('update.unreadable', $why($this->put(substr($raw, 0, -96)."\0\0", $this->site->base.'/y.zip')));
        self::assertSame('update.unreadable', $why($this->put('quatsch', $this->site->base.'/y.zip')));
        self::assertSame('update.too_old', $why($this->site->package('1.3.0', [], '1.1.0')));
        foreach (['my-workspace/versions/1.4.0/../../../data/x', '/etc/x', 'my-workspace\\..\\x', "my-workspace/a\0b", 'my-workspace/./x', 'C:/x'] as $n) {
            self::assertFalse(Zip::valid($n), $n);
        }
        self::assertSame('update.bad_names', $why($this->site->package('1.4.0', ['my-workspace/../../boese.php' => '<?php'])));
        self::assertSame('update.bad_names', $why($this->site->package('1.4.0', ['my-workspace/versions/1.4.0/VERSION' => 'a', 'my-workspace/versions/1.4.0/version' => 'b'])));
    }

    /** The download format: the package as one file next to install.php, both with a checksum */
    public function testPackageInsideTheDownload(): void
    {
        $wrap = function (string $inner, string $name, int $method = \ZipArchive::CM_STORE): string {
            $f = $this->site->base.'/'.$name.'.zip';
            $z = new \ZipArchive();
            $z->open($f, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $z->addFromString('workspace/install.php', '<?php');
            $z->addFile($inner, Package::INSIDE);
            $z->setCompressionName(Package::INSIDE, $method);
            $z->close();
            Package::seal($f);

            return $f;
        };
        $inner = $this->site->package('1.2.0');
        $file = $wrap($inner, 'laden');
        $p = Package::open($file);
        self::assertSame('1.2.0', $p->info['version']);
        self::assertNull($p->unpack($this->site->base.'/aus', 0, microtime(true) + 20));
        self::assertSame('1.2.0', trim((string) file_get_contents($this->site->base.'/aus/1.2.0/VERSION')));
        $why = static function (string $f): string {
            try {
                Package::open($f);

                return 'ok';
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }
        };
        $raw = (string) file_get_contents($file);
        foreach ([40, (int) (\strlen($raw) / 2), \strlen($raw) - 300] as $at) {
            $x = $raw;
            $x[$at] = \chr(\ord($x[$at]) ^ 1);
            self::assertSame('update.damaged', $why($this->put($x, $this->site->base.'/y.zip')), "Position $at");
        }
        self::assertSame('update.damaged', $why($wrap($this->put(substr_replace((string) file_get_contents($inner), 'X', 200, 1), $this->site->base.'/z.zip'), 'innen')));
        self::assertSame('update.unreadable', $why($wrap($inner, 'gepackt', \ZipArchive::CM_DEFLATE)));
    }

    public function testRedirectsStayWithGithub(): void
    {
        $from = 'https://github.com/deviablo/myworkspace/releases/latest/download/version.json';
        foreach (['https://github.com/x/y', 'https://release-assets.githubusercontent.com/a?b=c', 'https://GitHub.com/x'] as $u) {
            self::assertSame($u, Updates::follow($from, $u));
        }
        self::assertSame('https://github.com/x', Updates::follow($from, '/x'));
        foreach (['http://github.com/x', '//boese.example/x', 'https://boese.example/', 'https://githubusercontent.com.boese.example/', 'https://boesegithubusercontent.com/', 'https://github.com@boese.example/', 'https://a@github.com/', 'https://github.com:8443/', 'ftp://github.com/', 'x', ''] as $u) {
            self::assertNull(Updates::follow($from, $u), $u);
        }
    }

    public function testLinksInPackagesAreRefused(): void
    {
        $f = $this->site->base.'/l.zip';
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::CREATE);
        $z->addFromString('my-workspace/link', '/etc/passwd');
        $z->setExternalAttributesName('my-workspace/link', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $z->close();
        $this->expectExceptionMessage('update.bad_names');
        new Zip(fopen($f, 'rb'), (int) filesize($f));
    }

    public function testUnpackingBesideTheRunningVersion(): void
    {
        $p = Package::open($this->site->package('1.2.0'));
        $versions = $this->site->base.'/versions';
        $n = 0;
        $at = 0;
        while (null !== $at = $p->unpack($versions, $at, 0.0)) {
            self::assertDirectoryDoesNotExist($versions.'/1.2.0');
            self::assertLessThan(100, ++$n);
        }
        self::assertGreaterThan(2, $n);
        self::assertSame(Files::all($this->site->base.'/build-1.2.0'), Files::all($versions.'/1.2.0'));
        self::assertStringEqualsFile($versions.'/1.2.0/web/index.php', 'einstieg 1.2.0');
    }

    public function testUploadedByHand(): void
    {
        Files::put($this->site->base.'/current', '1.1.0');
        Machine::start($this->site->paths('1.1.0'), 'files', ['home' => '1.0.0', 'target' => '1.1.0']);
        $this->site->finish();
        self::assertSame([true, '1.1.0'], [$this->site->result()['ok'], $this->site->current()]);
        self::assertSame('update', (new Backups($this->site->paths()))->list()[0]['kind']);
    }

    public function testOnlyOneAtATime(): void
    {
        $this->update();
        $this->expectExceptionMessage('system.busy');
        $this->update();
    }

    public function testNoBackupMeansNoUpdate(): void
    {
        $before = $this->site->print();
        Files::remove($this->site->base.'/data/backups');
        file_put_contents($this->site->base.'/data/backups', 'kein Ordner');
        $this->update();
        $this->site->finish();
        self::assertSame([false, '1.0.0'], [$this->site->result()['ok'], $this->site->current()]);
        self::assertSame($before, $this->site->print());
    }

    /** If a request dies before its progress is saved, the next starts from the previous state */
    public function testEveryCallMayBeLostWhileRestoring(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            Files::put($this->site->base.'/data/note-images/7/b'.$i.'.png', str_repeat((string) $i, 5000));
        }
        $before = $this->site->print();
        $file = $this->site->base.'/data/backups/probe.wsb';
        Files::dir(\dirname($file));
        $key = random_bytes(32);
        $dump = new Dump($this->site->db(), $this->site->paths());
        $d = $dump->start($file, Vault::header(Vault::SERVER), true);
        while (!$dump->step($d, $key, microtime(true) + 1)) {
        }
        foreach ([3, 25, 70, 95] as $first) {
            Files::remove($this->site->base.'/data/note-images');
            $r = new Restore($this->site->db(), $this->site->paths());
            $s = $r->start($file, true);
            for ($i = 0; $i < $first && !$r->load($s, $key, 0.0); ++$i) {
            }
            do {
                $lost = $s;
                (new Restore($this->site->db(), $this->site->paths()))->load($lost, $key, microtime(true) + 5);
            } while (!(new Restore($this->site->db(), $this->site->paths()))->load($s, $key, microtime(true) + 5));
            self::assertSame($before, $this->site->print(), 'Broken off after '.$first);
        }
    }

    /** With FTP, "current" already names the new version; if that fails, the old one still keeps running */
    public function testFailedUploadByHandReturnsToTheOldVersion(): void
    {
        $before = $this->site->print();
        Files::put($this->site->base.'/current', '1.1.0');
        Machine::start($this->site->paths('1.1.0'), 'files', ['home' => '1.0.0', 'target' => '1.1.0']);
        $this->site->migrate = static function (): void { throw new \RuntimeException('kaputt'); };
        $this->site->finish();
        self::assertSame([false, '1.0.0'], [$this->site->result()['ok'], $this->site->current()]);
        self::assertSame($before, $this->site->print());
    }

    /** Only what was checked counts */
    public function testAppendedDataIsIgnored(): void
    {
        $file = $this->site->package('1.2.0');
        $h = fopen($file, 'rb');
        $size = (int) filesize($file);
        file_put_contents($file, (string) file_get_contents($this->site->package('9.9.9')), \FILE_APPEND);
        self::assertArrayHasKey('my-workspace/versions/1.2.0/VERSION', (new Zip($h, $size))->entries);
        $this->expectExceptionMessage('update.damaged');
        Package::open($file);
    }

    public function testFailedBackupLeavesNothingBehind(): void
    {
        $this->update();
        while ('backup' !== (Machine::job($this->site->paths())['step'] ?? '') || null === (Machine::job($this->site->paths())['s'] ?? null)) {
            $this->site->call(0.0);
        }
        $j = Machine::job($this->site->paths());
        file_put_contents($j['s']['file'], 'zerstört');
        Files::putJson(Machine::file($this->site->paths()), ['s' => ['phase' => 'db', 'table' => -5] + $j['s']] + $j);
        rename($this->site->base.'/data/keys/backup.key', $this->site->base.'/data/keys/weg');
        mkdir($this->site->base.'/data/keys/backup.key');
        $this->site->finish();
        self::assertSame([false, '1.0.0'], [$this->site->result()['ok'], $this->site->current()]);
        self::assertSame([], glob($this->site->base.'/data/backups/*.part'));
    }

    public function testLongJsonComesBack(): void
    {
        $db = $this->site->db();
        $long = (string) json_encode([str_repeat('ä', 300_000)]);
        $db->run('UPDATE members SET workdays = ?', [$long]);
        $before = $this->site->print();
        $file = $this->site->base.'/data/backups/probe.wsb';
        Files::dir(\dirname($file));
        $dump = new Dump($db, $this->site->paths());
        $d = $dump->start($file, Vault::header(Vault::SERVER), true);
        $key = random_bytes(32);
        while (!$dump->step($d, $key, microtime(true) + 5)) {
        }
        $db->run("UPDATE members SET workdays = '[]'");
        $r = new Restore($this->site->db(), $this->site->paths());
        $s = $r->start($file, true);
        while (!$r->load($s, $key, microtime(true) + 5)) {
        }
        self::assertSame($before, $this->site->print());
    }

    /** Say what is wrong instead of truncating or getting stuck */
    public function testTooLargeForTheNewDatabaseIsSaid(): void
    {
        $db = $this->site->db();
        $db->run("INSERT INTO notes (title, body, shared_all, version, created_at, updated_at, owner_id) SELECT 'Lang', REPEAT('ä', 700000), 0, 1, NOW(), NOW(), MIN(id) FROM members");
        $file = $this->site->base.'/data/backups/probe.wsb';
        Files::dir(\dirname($file));
        $dump = new Dump($db, $this->site->paths());
        $d = $dump->start($file, Vault::header(Vault::SERVER), true);
        $key = random_bytes(32);
        while (!$dump->step($d, $key, microtime(true) + 5)) {
        }
        $back = function (int $packet) use ($file, $key): void {
            $to = $this->site->db();
            $to->packet = $packet;
            $r = new Restore($to, $this->site->paths());
            $s = $r->start($file, true);
            while (!$r->load($s, $key, microtime(true) + 5)) {
            }
        };
        $before = $this->site->print();
        $back($db->packet);
        self::assertSame($before, $this->site->print());
        $this->expectExceptionMessage('backup.packet');
        $back(1_200_000);
    }
}
