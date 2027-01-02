<?php

declare(strict_types=1);

namespace App\System;

/**
 * Checks and restores a backup piece by piece. The whole file must be verified before the first change.
 * Every step can be repeated: if a request is interrupted, the next one continues from the last saved progress.
 */
final class Restore
{
    /** What may follow the last bracket, with strings as "?" */
    private const OPTIONS = 'ENGINE=InnoDB(?: (?:AUTO_INCREMENT=\d+|DEFAULT CHARSET=\w+|COLLATE=\w+|ROW_FORMAT=\w+|COMMENT=\?))*';

    /** @var list<string>|null */
    private ?array $tables = null;

    public function __construct(private readonly ?Database $db, private readonly Paths $paths) {}

    /** @return array<string, mixed> */
    public function start(string $file, bool $sessions = false): array
    {
        return ['file' => $file, 'offset' => 31, 'index' => 0, 'phase' => 'check', 'table' => null, 'seen' => [], 'manifest' => null, 'sessions' => $sessions, 'end' => false, 'size' => (int) @filesize($file), 'rows' => 0];
    }

    /**
     * Reads the whole file without changing anything.
     *
     * @param array<string, mixed> $s
     *
     * @return bool finished
     */
    public function check(array &$s, string $key, float $until): bool
    {
        $v = Vault::read($s['file'], $key, $s['index'], $s['offset']);
        do {
            $x = $v->next();
            if (null === $x) {
                if (!$s['end']) {
                    throw new \RuntimeException('backup.damaged');
                }

                return true;
            }
            [$type, $data] = $x;
            if ($s['end'] || ('M' === $type) !== (null === $s['manifest'])) {
                throw new \RuntimeException('backup.damaged');
            }
            switch ($type) {
                case 'M':
                    $s['manifest'] = self::manifest($data);
                    break;
                case 'T':
                    $this->table(self::unpack($data));
                    break;
                case 'F':
                    self::file($data);
                    break;
                case 'K':
                    self::secret(self::unpack($data));
                    break;
                case 'R':
                    $s['rows'] += \count(self::unpack(self::inflate($data)));
                    break;
                case 'L':
                    self::unpack(self::inflate($data));
                    break;
                case 'E':
                    $e = self::unpack($data);
                    if (($e['frames'] ?? null) !== $v->index - 1 || ($e['rows'] ?? null) !== $s['rows']) {
                        throw new \RuntimeException('backup.damaged');
                    }
                    $s['end'] = true;
                    break;
                default:
                    throw new \RuntimeException('backup.damaged');
            }
            [$s['index'], $s['offset']] = [$v->index, $v->offset];
        } while (microtime(true) < $until);

        return false;
    }

    /**
     * False for a backup from a newer version, with migrations this program does not know.
     *
     * @param array<string, mixed> $manifest
     */
    public static function fits(array $manifest, string $program): bool
    {
        return [] === array_diff($manifest['migrations'], Database::known($program));
    }

    /**
     * Files and keys are kept aside until the end and swapped in only once the database is complete.
     *
     * @param array<string, mixed> $s
     *
     * @return bool finished
     */
    public function load(array &$s, string $key, float $until): bool
    {
        $db = $this->db ?? throw new \LogicException();
        // At least one chunk per request, otherwise a very slow web space would never get anywhere
        $new = $this->paths->work().'/files';
        if ('check' === $s['phase']) {
            if (!Files::remove($new, max($until, microtime(true) + 1))) {
                return false;
            }
            // Create empty folders too: when swapping, a missing one means it is already in place
            foreach (Dump::DIRS as $d) {
                Files::dir($new.'/'.$d);
            }
            $s = ['phase' => 'load', 'offset' => 31, 'index' => 0, 'table' => null, 'seen' => []] + $s;
        }
        if ('load' === $s['phase']) {
            $db->pdo->exec('SET SESSION foreign_key_checks = 0');
            $db->pdo->exec('SET SESSION unique_checks = 0');
            $v = Vault::read($s['file'], $key, $s['index'], $s['offset']);
            do {
                [$type, $data] = $v->next() ?? throw new \RuntimeException('backup.damaged');
                match ($type) {
                    'T' => $this->create($db, $s, $this->table(self::unpack($data))),
                    'R' => $this->insert($db, $s, self::unpack(self::inflate($data))),
                    'L' => $this->long($db, $s, self::unpack(self::inflate($data))),
                    'F' => $this->write($new, self::file($data)),
                    'K' => $this->keep($new, self::secret(self::unpack($data))),
                    'E' => $s['phase'] = 'tidy',
                    default => null,
                };
                [$s['index'], $s['offset']] = [$v->index, $v->offset];
            } while ('load' === $s['phase'] && microtime(true) < $until);

            // Each phase starts only after the progress before it is saved. Otherwise a request after a crash would load only
            // the last piece again and swap the already complete folders for partial ones.
            return false;
        }
        if ('tidy' === $s['phase']) {
            // Tables from a newer version, then dangling references (the backup ran over several requests)
            $db->pdo->exec('SET SESSION foreign_key_checks = 0');
            foreach (array_diff($db->existing(), $s['seen']) as $t) {
                $db->pdo->exec("DROP TABLE `$t`");
            }
            $this->orphans($db);
            $s['phase'] = 'swap';

            return false;
        }
        if ('swap' === $s['phase']) {
            $this->swap($new);
            $s['phase'] = 'done';
        }

        return 'done' === $s['phase'];
    }

    /**
     * @param array<string, mixed>                                                                    $s
     * @param array{name: string, create: string, columns: list<string>, binary: list<string>} $t
     */
    private function create(Database $db, array &$s, array $t): void
    {
        $db->pdo->exec("DROP TABLE IF EXISTS `{$t['name']}`");
        $sql = $t['create'];
        // The newest collations have different names in MariaDB and MySQL
        if (preg_match_all('/utf8mb4_(?:0900|uca1400)_\w+/', $sql, $m)) {
            $have = $db->column('SELECT collation_name FROM information_schema.collations');
            foreach (array_diff(array_unique($m[0]), $have) as $c) {
                $sql = str_replace($c, 'utf8mb4_unicode_ci', $sql);
            }
        }
        $db->pdo->exec($sql);
        unset($t['create']);
        $s['table'] = $t;
        $s['seen'] = array_values(array_unique([...$s['seen'], $t['name']]));
    }

    /**
     * @param array<string, mixed>     $s
     * @param list<list<string|null>> $rows
     */
    private function insert(Database $db, array $s, array $rows): void
    {
        $t = $s['table'] ?? throw new \RuntimeException('backup.damaged');
        if (\in_array($t['name'], Database::SESSIONS, true) && !$s['sessions']) {
            return;
        }
        $n = \count($t['columns']);
        $bin = array_map(static fn (string $c) => \in_array($c, $t['binary'], true), $t['columns']);
        $cols = '(`'.implode('`,`', $t['columns']).'`)';
        $db->pdo->beginTransaction();
        try {
            foreach (array_chunk($rows, max(1, min(100, intdiv(20000, $n)))) as $part) {
                $p = [];
                foreach ($part as $r) {
                    if (\count($r) !== $n) {
                        throw new \RuntimeException('backup.damaged');
                    }
                    foreach ($r as $i => $x) {
                        $p[] = null !== $x && $bin[$i] ? base64_decode($x, true) : $x;
                    }
                }
                // Replace instead of insert: the same piece may come again after an interruption
                $db->run('REPLACE INTO `'.$t['name'].'` '.$cols.' VALUES '.implode(',', array_fill(0, \count($part), '('.implode(',', array_fill(0, $n, '?')).')')), $p);
            }
            $db->pdo->commit();
        } catch (\Throwable $e) {
            $db->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed>                                                              $s
     * @param array{pk: array<string, string>, column: string, at: int, data: string} $x
     */
    private function long(Database $db, array $s, array $x): void
    {
        $t = $s['table'] ?? throw new \RuntimeException('backup.damaged');
        if (!\in_array($x['column'], $t['columns'], true) || array_diff(array_keys($x['pk']), $t['columns'])) {
            throw new \RuntimeException('backup.damaged');
        }
        if (\in_array($t['name'], Database::SESSIONS, true) && !$s['sessions']) {
            return;
        }
        $c = $x['column'];
        $data = \in_array($c, $t['binary'], true) ? base64_decode($x['data'], true) : $x['data'];
        $id = array_map(static fn (string $y) => base64_decode($y, true), array_values($x['pk']));
        $where = '`'.implode('` = ? AND `', array_keys($x['pk'])).'` = ?';
        // This database accepts nothing longer, not even in pieces: say so rather than truncate silently
        if ($x['at'] > 0 && $db->packet < \strlen((string) $data) + (int) ($db->column("SELECT OCTET_LENGTH(`$c`) FROM `{$t['name']}` WHERE $where", $id)[0] ?? 0)) {
            throw new \RuntimeException('backup.packet');
        }
        // Append only if everything up to exactly this point is already there
        0 === $x['at'] ? $db->run("UPDATE `{$t['name']}` SET `$c` = ? WHERE $where", [$data, ...$id])
            : $db->run("UPDATE `{$t['name']}` SET `$c` = CONCAT(`$c`, ?) WHERE $where AND CHAR_LENGTH(`$c`) = ?", [$data, ...$id, $x['at']]);
    }

    /** @param array{array{path: string, at: int, end: bool}, string} $f */
    private function write(string $dir, array $f): void
    {
        [$m, $data] = $f;
        $to = $dir.'/'.$m['path'];
        Files::dir(\dirname($to));
        $h = @fopen($to, 'c');
        if (false === $h || !ftruncate($h, $m['at']) || 0 !== fseek($h, $m['at']) || \strlen($data) !== @fwrite($h, $data)) {
            throw new \RuntimeException('system.no_space');
        }
        fclose($h);
        chmod($to, 0600);
    }

    /** @param array{name: string, data: string} $k */
    private function keep(string $dir, array $k): void { Files::put($dir.'/keys/'.$k['name'], (string) base64_decode($k['data'], true)); }

    /** References to rows that do not exist: clear them or remove the row, as the database itself would have done */
    private function orphans(Database $db): void
    {
        $fks = $db->rows('SELECT k.table_name, k.column_name, k.referenced_table_name, k.referenced_column_name, r.delete_rule FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name AND r.table_name = k.table_name WHERE k.table_schema = DATABASE() AND k.referenced_table_name IS NOT NULL');
        for ($round = 0; $round < 10; ++$round) {
            $n = 0;
            foreach ($fks as [$t, $c, $rt, $rc, $rule]) {
                if (!\in_array($t, $db->tables, true) || !preg_match('/^\w+\|\w+\|\w+$/D', $c.'|'.$rt.'|'.$rc)) {
                    continue;
                }
                $n += $t === $rt
                    ? ('SET NULL' === $rule ? $db->run("UPDATE `$t` a LEFT JOIN `$rt` b ON b.`$rc` = a.`$c` SET a.`$c` = NULL WHERE a.`$c` IS NOT NULL AND b.`$rc` IS NULL") : 0)
                    : $db->run('SET NULL' === $rule ? "UPDATE `$t` a LEFT JOIN `$rt` b ON b.`$rc` = a.`$c` SET a.`$c` = NULL WHERE a.`$c` IS NOT NULL AND b.`$rc` IS NULL" : "DELETE a FROM `$t` a LEFT JOIN `$rt` b ON b.`$rc` = a.`$c` WHERE a.`$c` IS NOT NULL AND b.`$rc` IS NULL");
            }
            if (0 === $n) {
                return;
            }
        }
    }

    /** Repeatable: what has been swapped is no longer in the new folder */
    private function swap(string $new): void
    {
        $old = Files::dir($this->paths->work().'/files-old');
        foreach (Dump::DIRS as $d) {
            if (!is_dir($new.'/'.$d)) {
                continue;
            }
            if (is_dir($this->paths->data.'/'.$d)) {
                Files::remove($old.'/'.$d);
                rename($this->paths->data.'/'.$d, $old.'/'.$d) || throw new \RuntimeException('system.no_write');
            }
            rename($new.'/'.$d, $this->paths->data.'/'.$d) || throw new \RuntimeException('system.no_write');
        }
        foreach (Dump::KEYS as $k) {
            if (is_file($new.'/keys/'.$k)) {
                Files::dir($this->paths->keys());
                Files::put($this->paths->keys().'/'.$k, (string) file_get_contents($new.'/keys/'.$k));
            }
        }
        Files::remove($old);
        Files::remove($new);
    }


    /** @return array<string, mixed> */
    private static function manifest(string $data): array
    {
        $m = self::unpack($data);
        if (1 !== ($m['format'] ?? null) || !\is_array($m['migrations'] ?? null) || !\is_string($m['version'] ?? null) || !\is_string($m['created'] ?? null) || !array_is_list($m['migrations'])) {
            throw new \RuntimeException('backup.newer');
        }

        return $m;
    }

    /**
     * Allows only the creation of our own tables: the file may be crafted, and other tables in the same database must neither
     * disappear nor be read.
     *
     * @param array<mixed> $t
     *
     * @return array{name: string, create: string, columns: list<string>, binary: list<string>}
     */
    private function table(array $t): array
    {
        $names = static fn (mixed $l): bool => \is_array($l) && array_is_list($l) && [] === array_filter($l, static fn ($c) => !\is_string($c) || !preg_match('/^[a-z0-9_]+$/iD', $c));
        $this->tables ??= Database::names($this->paths->programs());
        if (!\is_string($t['name'] ?? null) || !\in_array($t['name'], $this->tables, true) || !\is_string($t['create'] ?? null) || !$names($t['columns'] ?? null) || !$names($t['binary'] ?? null) || !self::harmless($t['name'], $t['create'], $this->tables)) {
            throw new \RuntimeException('backup.damaged');
        }

        return ['name' => $t['name'], 'create' => $t['create'], 'columns' => $t['columns'], 'binary' => $t['binary']];
    }

    /** @param list<string> $tables */
    private static function harmless(string $name, string $sql, array $tables): bool
    {
        // Without strings (?) and names (`) only words, numbers and brackets remain, as SHOW CREATE TABLE prints them
        $odd = false;
        $bare = (string) preg_replace_callback("/'(?:[^'\\\\]|''|\\\\.)*'|`[^`]*`/s", static function (array $m) use (&$odd): string {
            if ('`' !== $m[0][0]) {
                return '?';
            }
            $odd = $odd || !preg_match('/^`\w+`$/D', $m[0]);

            return '`';
        }, $sql);
        // Our names are plain words. A doubled ` inside a name would smuggle in SQL wherever the name is used later
        if ($odd || str_contains($bare, '``') || !str_starts_with($sql, 'CREATE TABLE `'.$name."` (\n") || !preg_match('/\n\) '.self::OPTIONS.'$/D', $bare)
            || preg_match('/[^\w\s(),=?`]/', $bare) || preg_match('/\b(?:SELECT|AS|DIRECTORY|CONNECTION|TRIGGER|PARTITION|UNION|LIKE|INTO)\b/i', $bare)) {
            return false;
        }
        preg_match_all('/REFERENCES\s+`([^`]*)`/i', $sql, $m);
        if (array_diff($m[1], $tables) || \count($m[1]) !== preg_match_all('/\bREFERENCES\b/i', $bare)) {
            return false;
        }
        // A name before a bracket would otherwise be a function; allowed are keys, references and the length within a key
        if (preg_match('/`\s*\(/', (string) preg_replace(['/\bKEY\s+(?:`\s+)?\((?:`(?:\(\d+\))?,?\s*)+\)/i', '/\b(?:TABLE|REFERENCES)\s+`\s*\(/i'], ['KEY', '('], $bare))) {
            return false;
        }
        // Only a data type, a key or one of the two allowed functions may precede a bracket
        preg_match_all('/(\w+)\s*\(/', $bare, $m);

        return [] === array_diff(array_map(strtolower(...), $m[1]), ['varchar', 'char', 'varbinary', 'binary', 'int', 'bigint', 'smallint', 'tinyint', 'decimal', 'datetime', 'timestamp', 'time', 'key', 'check', 'json_valid', 'current_timestamp']);
    }

    /** @return array{array{path: string, at: int, end: bool}, string} */
    private static function file(string $data): array
    {
        $n = strpos($data, "\n");
        $m = false === $n ? [] : self::unpack(substr($data, 0, $n));
        if (!\is_string($m['path'] ?? null) || !Dump::validPath($m['path']) || !\is_int($m['at'] ?? null) || $m['at'] < 0) {
            throw new \RuntimeException('backup.damaged');
        }

        return [['path' => $m['path'], 'at' => $m['at'], 'end' => (bool) ($m['end'] ?? false)], substr($data, (int) $n + 1)];
    }

    /**
     * @param array<mixed> $k
     *
     * @return array{name: string, data: string}
     */
    private static function secret(array $k): array
    {
        if (!\in_array($k['name'] ?? null, Dump::KEYS, true) || !\is_string($k['data'] ?? null)) {
            throw new \RuntimeException('backup.damaged');
        }

        return ['name' => $k['name'], 'data' => $k['data']];
    }

    private static function inflate(string $data): string
    {
        // Upper limit, so that a crafted piece cannot fill the memory
        $x = @gzinflate($data, 16_777_216);

        return false === $x ? throw new \RuntimeException('backup.damaged') : $x;
    }

    /** @return array<mixed> */
    private static function unpack(string $data): array
    {
        $x = json_decode($data, true);

        return \is_array($x) ? $x : throw new \RuntimeException('backup.damaged');
    }
}
