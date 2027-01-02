<?php

declare(strict_types=1);

namespace App\System;

/** Database access without the rest of the program: backup and restore must work even when a new version does not start. */
final class Database
{
    public readonly \PDO $pdo;
    /** @var list<string> tables that belong to the workspace; others in the same database are left alone */
    public readonly array $tables;
    /** Maximum number of bytes the database accepts for one value */
    public int $packet;

    /** Left out of backups, except the safety copy for the way back: everyone signs in again, and devices re-register on the next visit */
    public const SESSIONS = ['sessions', 'rememberme_token', 'member_sessions', 'push_devices', 'push_messages'];

    public function __construct(#[\SensitiveParameter] string $url, string ...$programs)
    {
        $u = parse_url($url);
        if (!\is_array($u) || !isset($u['host'], $u['path'])) {
            throw new \RuntimeException('system.no_database');
        }
        $o = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_STRINGIFY_FETCHES => true, \PDO::ATTR_TIMEOUT => 10];
        // Exactly one statement per call, even if a backup contained something else
        $o[\defined('Pdo\Mysql::ATTR_MULTI_STATEMENTS') ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS : \PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
        $o[\defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = false;
        parse_str($u['query'] ?? '', $q);
        $at = \is_string($q['unix_socket'] ?? null) ? 'unix_socket='.$q['unix_socket'] : 'host='.rawurldecode($u['host']).';port='.($u['port'] ?? 3306);
        try {
            $this->pdo = new \PDO('mysql:'.$at.';dbname='.rawurldecode(ltrim($u['path'], '/')).';charset=utf8mb4', rawurldecode($u['user'] ?? ''), rawurldecode($u['pass'] ?? ''), $o);
        } catch (\PDOException) {
            throw new \RuntimeException('system.no_database');
        }
        $this->pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        $this->packet = (int) $this->column('SELECT @@max_allowed_packet')[0];
        $this->tables = self::names($programs);
    }

    /**
     * @param array<string> $programs
     *
     * @return list<string> tables created by any of these versions
     */
    public static function names(array $programs): array
    {
        $names = ['doctrine_migration_versions'];
        foreach ($programs as $p) {
            foreach (glob($p.'/migrations/*.php') ?: [] as $f) {
                preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?([a-z_]+)`?/', (string) file_get_contents($f), $m);
                array_push($names, ...$m[1]);
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    public static function url(\Doctrine\DBAL\Connection $c): string
    {
        $p = $c->getParams();

        return \sprintf('mysql://%s:%s@%s:%d/%s%s', rawurlencode((string) ($p['user'] ?? '')), rawurlencode((string) ($p['password'] ?? '')), $p['host'] ?? 'localhost', $p['port'] ?? 3306, rawurlencode((string) $c->getDatabase()), isset($p['unix_socket']) ? '?unix_socket='.rawurlencode($p['unix_socket']) : '');
    }

    /** @return list<string> own tables that currently exist */
    public function existing(): array
    {
        return array_values(array_intersect($this->tables, $this->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\'')));
    }

    /**
     * @param list<mixed> $p
     *
     * @return list<string>
     */
    public function column(string $sql, array $p = []): array { return array_map(static fn (array $r) => (string) $r[0], $this->rows($sql, $p)); }

    /**
     * @param list<mixed> $p
     *
     * @return list<array<int, string|null>>
     */
    public function rows(string $sql, array $p = []): array
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        $out = $s->fetchAll(\PDO::FETCH_NUM);
        $s->closeCursor();

        return $out;
    }

    /** @param list<mixed> $p */
    public function run(string $sql, array $p = []): int
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        $n = $s->rowCount();
        $s->closeCursor();

        return $n;
    }

    /** @return list<string> */
    public function migrations(): array
    {
        return \in_array('doctrine_migration_versions', $this->existing(), true) ? $this->column('SELECT version FROM doctrine_migration_versions ORDER BY version') : [];
    }

    /** @return list<string> migrations this program knows */
    public static function known(string $program): array
    {
        $out = array_map(static fn (string $f) => 'DoctrineMigrations\\'.basename($f, '.php'), glob($program.'/migrations/*.php') ?: []);
        sort($out);

        return $out;
    }
}
