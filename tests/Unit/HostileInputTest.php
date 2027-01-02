<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Log\Mask;
use App\System\Dump;
use App\System\Paths;
use App\System\Restore;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostileInputTest extends TestCase
{
    private const GOOD = "CREATE TABLE `notes` (\n  `id` int(11) NOT NULL AUTO_INCREMENT,\n  `title` varchar(200) NOT NULL DEFAULT 'select (x) # -- /*',\n  `x` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`x`)),\n  PRIMARY KEY (`id`),\n  KEY `a` (`title`(191),`id`),\n  CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `members` (`id`) ON DELETE CASCADE\n) ENGINE=InnoDB";

    private static function table(string $name, string $create): mixed
    {
        $r = new Restore(null, Paths::of(\dirname(__DIR__, 2)));

        return (new \ReflectionMethod($r, 'table'))->invoke($r, ['name' => $name, 'create' => $create, 'columns' => ['id'], 'binary' => []]);
    }

    public function testRealTablesAreAccepted(): void
    {
        foreach (['', ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', " AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COMMENT='it''s'"] as $end) {
            self::assertIsArray(self::table('notes', self::GOOD.$end));
        }
    }

    public function testServerOptionsAreLeftOut(): void
    {
        foreach ([' DEFAULT CHARSET=utf8mb4 STATS_PERSISTENT=0', " AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci /*!80016 ENCRYPTION='Y' */", ' `PAGE_COMPRESSED`=1'] as $end) {
            self::assertIsArray(self::table('notes', Dump::plain(self::GOOD.$end)));
        }
        self::assertStringEndsWith(') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', Dump::plain(self::GOOD.' DEFAULT CHARSET=utf8mb4 STATS_PERSISTENT=0'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function hostile(): iterable
    {
        yield 'fremde Tabelle' => ['wp_users', str_replace('`notes`', '`wp_users`', self::GOOD)];
        yield 'klein geschrieben' => ['notes', self::GOOD.' select user_pass as title from wp_users'];
        yield 'im Kommentar versteckt' => ['notes', self::GOOD."/*'*/ IGNORE SELECT 1 FROM wp_users /*'*/"];
        yield 'Datei lesen' => ['notes', str_replace("'select (x) # -- /*'", "(load_file('/etc/passwd'))", self::GOOD)];
        yield 'anderer Ordner' => ['notes', self::GOOD." data directory='/tmp'"];
        yield 'zweite Anweisung' => ['notes', self::GOOD.'; DROP TABLE x'];
        yield 'doubled backtick' => ['notes', "CREATE TABLE `notes` (\n  `id` int(11) NOT NULL,\n  `id`` JOIN wp_users w SET w.user_pass=1#` int(11) DEFAULT NULL,\n  CONSTRAINT `f` FOREIGN KEY (`id`` JOIN wp_users w SET w.user_pass=1#`) REFERENCES `members` (`id`) ON DELETE SET NULL\n) ENGINE=InnoDB"];
        yield 'doubled backtick, plain words' => ['notes', "CREATE TABLE `notes` (\n  `a``b` int(11)\n) ENGINE=InnoDB"];
        yield 'kopiert' => ['notes', "CREATE TABLE `notes` (\n  `id` int(11)\n) ENGINE=InnoDB AS TABLE wp_users"];
        yield 'Funktion als Name' => ['notes', str_replace("'select (x) # -- /*'", "`load_file`('/etc/passwd')", self::GOOD)];
        yield 'Funktion in der Prüfung' => ['notes', str_replace('json_valid(`x`)', '`sleep`(10)', self::GOOD)];
        yield 'Verweis auf fremde Tabelle' => ['notes', str_replace('REFERENCES `members`', 'REFERENCES `wp_users`', self::GOOD)];
        yield 'Verweis auf fremde Datenbank' => ['notes', str_replace('REFERENCES `members`', 'REFERENCES `andere`.`members`', self::GOOD)];
        yield 'Anführungszeichen' => ['notes', str_replace('NOT NULL AUTO', 'NOT NULL COMMENT "x" AUTO', self::GOOD)];
    }

    #[DataProvider('hostile')]
    public function testHostileTablesAreRefused(string $name, string $create): void
    {
        $this->expectExceptionMessage('backup.damaged');
        self::table($name, $create);
    }

    public function testOnlyOwnFileNames(): void
    {
        foreach (['avatars/3.jpg', 'avatars/box-3.jpg', 'note-images/4/'.str_repeat('a', 24).'.png', 'note-files/4/'.str_repeat('a', 24), 'uploads/2/'.str_repeat('b', 24), 'uploads/2/'.str_repeat('b', 24).'.json'] as $p) {
            self::assertTrue(Dump::validPath($p), $p);
        }
        foreach (['uploads/index.php', 'uploads/2/index.php', 'avatars/3.php', 'avatars/.htaccess', 'note-images/4/a.php', 'note-files/4/a.php', 'note-files/4/'.str_repeat('a', 24).'.php', 'uploads/../keys/app.key', 'keys/app.key', "avatars/3.jpg\n"] as $p) {
            self::assertFalse(Dump::validPath($p), $p);
        }
    }

    public function testSecretLinksStayOutOfTheLog(): void
    {
        $s = str_repeat('a1', 16);
        $r = (new Mask())(new LogRecord(new \DateTimeImmutable(), 'request', Level::Error, 'Matched /cron/'.$s, ['request_uri' => 'https://x.example/reply/'.$s.'?s=yes', 'route_parameters' => ['_route' => 'cron', 'secret' => $s, 'token' => $s], 'n' => 3]));
        self::assertStringNotContainsString($s, (string) json_encode($r->toArray()));
        $r = (new Mask())(new LogRecord(new \DateTimeImmutable(), 'request', Level::Error, 'x', ['exception' => new \RuntimeException('GET /invite/'.$s, 0, new \LogicException('/reply/'.$s))]));
        self::assertStringNotContainsString($s, (string) json_encode($r->toArray()));
        self::assertSame(\RuntimeException::class, $r->context['exception']['class']);
        $r = (new Mask())(new LogRecord(new \DateTimeImmutable(), 'request', Level::Error, '', ['route_parameters' => ['_route' => 'cron', 'secret' => $s], 'n' => 3]));
        self::assertSame(['cron', 3], [$r->context['route_parameters']['_route'], $r->context['n']]);
    }

    /** The front script and the application must read the same request alike, or anyone could abort an update from outside */
    public function testFrontAndGateAgree(): void
    {
        $front = (string) file_get_contents(\dirname(__DIR__, 2).'/deploy/web/index.php');
        $gate = (string) file_get_contents(\dirname(__DIR__, 2).'/src/System/Gate.php');
        self::assertStringContainsString("'#^/(?:_work$|cron/)#'", $front);
        self::assertStringContainsString("'#^/(?:_work$|cron/)#'", $gate);
        self::assertStringNotContainsString('parse_url', $gate);
    }
}
