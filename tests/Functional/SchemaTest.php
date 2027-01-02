<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Install\SchemaUpdater;
use App\Install\UnknownDatabase;
use Doctrine\DBAL\Connection;

final class SchemaTest extends WorkspaceTestCase
{
    public function testForeignDatabaseIsLeftAlone(): void
    {
        $db = static::getContainer()->get(Connection::class);
        $updater = static::getContainer()->get(SchemaUpdater::class);
        self::assertSame(0, $updater->run());

        $db->insert('doctrine_migration_versions', ['version' => 'DoctrineMigrations\\Version20261129000001', 'executed_at' => '2026-11-29 00:00:00', 'execution_time' => 1]);
        try {
            $updater->run();
            self::fail('Someone else\'s database must not be touched.');
        } catch (UnknownDatabase $e) {
            self::assertSame('system.other_database', $e->getMessage());
        } finally {
            $db->delete('doctrine_migration_versions', ['version' => 'DoctrineMigrations\\Version20261129000001']);
        }
    }

    /** MySQL 8 allows no default values for long text and JSON columns */
    public function testNoDefaultsForLongColumns(): void
    {
        $sql = implode('', array_map(static fn (string $f) => (string) file_get_contents($f), glob(\dirname(__DIR__, 2).'/migrations/*.php') ?: []));
        self::assertDoesNotMatchRegularExpression('/\b(?:LONG|MEDIUM|TINY)?(?:TEXT|BLOB)\b(?: CHARACTER SET \w+)? DEFAULT (?!NULL)|\bJSON DEFAULT (?!NULL)/', $sql);
    }
}
