<?php

declare(strict_types=1);

namespace App\System;

/**
 * Writes a backup piece by piece over any number of requests; the caller stores the progress.
 * Mails are not included, they stay with the provider.
 */
final class Dump
{
    public const DIRS = ['avatars', 'note-images', 'note-files', 'uploads'];
    /** Without them, stored mailbox credentials would be unreadable. The cron address and the backup key belong to the web space. */
    public const KEYS = ['app.key', 'push.key'];
    /** Bytes of text per chunk; larger values are split */
    private const ROWS = 524_288, LONG = 262_144, FILE = 524_288;

    /** @var array<int, string>|null */
    private ?array $list = null;

    public function __construct(private readonly Database $db, private readonly Paths $paths) {}

    /**
     * @param bool $sessions include sign-ins, so that nobody is signed out after an aborted update; never for downloads
     *
     * @return array<string, mixed>
     */
    public function start(string $file, string $header, bool $sessions = false): array
    {
        $version = Paths::versionOf($this->paths->program);

        return ['file' => $file, 'offset' => Vault::create($file, $header), 'index' => 0, 'phase' => 'head', 'table' => 0, 'after' => null, 'path' => '', 'at' => 0, 'rows' => 0, 'files' => 0,
            'sessions' => $sessions, 'manifest' => ['format' => 1, 'version' => $version, 'created' => gmdate(\DATE_ATOM), 'migrations' => $this->db->migrations(), 'tables' => $this->db->existing()]];
    }

    /**
     * @param array<string, mixed> $s
     *
     * @return bool finished
     */
    public function step(array &$s, string $key, float $until): bool
    {
        $v = Vault::append($s['file'], $key, $s['index'], $s['offset']);
        // A consistent snapshot within one request; restoring cleans up what disappears between requests
        $this->db->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            do {
                $done = match ($s['phase']) {
                    'head' => $this->head($s, $v),
                    'db' => $this->rows($s, $v),
                    default => $this->files($s, $v),
                };
            } while (!$done && microtime(true) < $until);
            $v->flush();
            [$s['index'], $s['offset']] = [$v->index, $v->offset];
        } finally {
            $this->db->pdo->exec('ROLLBACK');
        }

        return $done;
    }

    /** @param array<string, mixed> $s */
    private function head(array &$s, Vault $v): bool
    {
        $v->add('M', self::pack($s['manifest']));
        foreach (self::KEYS as $k) {
            if (is_file($f = $this->paths->keys().'/'.$k)) {
                $v->add('K', self::pack(['name' => $k, 'data' => base64_encode((string) file_get_contents($f))]));
            }
        }
        $s['phase'] = 'db';

        return false;
    }

    /** Drops server-specific options after the last bracket: another server might not know them */
    public static function plain(string $create): string
    {
        $at = strrpos($create, "\n) ");
        if (false === $at) {
            return $create;
        }
        preg_match_all("/\\b(?:DEFAULT CHARSET|COLLATE|ROW_FORMAT)=\\w+/", substr($create, $at), $m);

        return substr($create, 0, $at)."\n) ENGINE=InnoDB".implode('', array_map(static fn (string $o): string => ' '.$o, $m[0]));
    }

    /** @param array<string, mixed> $s */
    private function rows(array &$s, Vault $v): bool
    {
        $t = $s['manifest']['tables'][$s['table']] ?? null;
        if (null === $t) {
            $s['phase'] = 'files';

            return false;
        }
        $cols = $this->db->rows('SELECT column_name, data_type, column_key FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position', [$t]);
        $pk = $this->db->column('SELECT column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = \'PRIMARY\' ORDER BY ordinal_position', [$t]);
        if (!$pk) {
            throw new \LogicException('No primary key: '.$t);
        }
        if (array_filter($cols, static fn (array $c) => !preg_match('/^\w+$/D', (string) $c[0]))) {
            throw new \LogicException('Strange column: '.$t);
        }
        if (null === $s['after']) {
            $create = self::plain((string) $this->db->rows('SHOW CREATE TABLE `'.$t.'`')[0][1]);
            $v->add('T', self::pack(['name' => $t, 'create' => $create, 'columns' => array_column($cols, 0), 'binary' => array_values(array_map(static fn (array $c) => $c[0], array_filter($cols, static fn (array $c) => str_contains((string) $c[1], 'binary') || str_contains((string) $c[1], 'blob'))))]));
            $s['after'] = [];
        }
        if (\in_array($t, Database::SESSIONS, true) && !$s['sessions']) {
            ++$s['table'];
            $s['after'] = null;

            return false;
        }
        // Columns the database validates as JSON must never be half filled, so they are written in one piece
        preg_match_all('/json_valid\(`(\w+)`\)/i', (string) $this->db->rows('SHOW CREATE TABLE `'.$t.'`')[0][1], $json);
        $binary = $long = [];
        foreach ($cols as $i => [$name, $type]) {
            $binary[$i] = str_contains((string) $type, 'binary') || str_contains((string) $type, 'blob');
            if (\in_array($type, ['longtext', 'mediumtext', 'text', 'longblob', 'mediumblob', 'blob'], true) && !\in_array($name, $json[1], true)) {
                $long[$i] = $name;
            }
        }
        // Very long values are written separately in parts, so the query only returns their length
        $select = [];
        foreach ($cols as $i => [$name]) {
            $select[] = isset($long[$i]) ? \sprintf('IF(CHAR_LENGTH(`%1$s`) > %2$d, NULL, `%1$s`)', $name, self::LONG) : "`$name`";
        }
        foreach ($long as $name) {
            $select[] = "CHAR_LENGTH(`$name`)";
        }
        $where = $s['after'] ? ' WHERE (`'.implode('`,`', $pk).'`) > ('.implode(',', array_fill(0, \count($pk), '?')).')' : '';
        $q = $this->db->pdo->prepare('SELECT '.implode(',', $select)." FROM `$t`$where ORDER BY `".implode('`,`', $pk).'` LIMIT 2000');
        $q->execute(array_map(static fn (string $x) => base64_decode($x, true), $s['after']));
        $at = array_map(static fn (string $p) => array_search($p, array_column($cols, 0), true), $pk);
        $out = $pieces = [];
        $size = $n = 0;
        while ($size < self::ROWS && $r = $q->fetch(\PDO::FETCH_NUM)) {
            $s['after'] = array_map(static fn ($i) => base64_encode((string) $r[$i]), $at);
            $row = \array_slice($r, 0, \count($cols));
            foreach (array_keys($long) as $j => $i) {
                if ((int) $r[\count($cols) + $j] > self::LONG) {
                    $pieces[] = [$s['after'], $long[$i], (int) $r[\count($cols) + $j], $binary[$i]];
                    $row[$i] = '';
                }
            }
            foreach ($row as $i => $x) {
                $row[$i] = null !== $x && $binary[$i] ? base64_encode($x) : $x;
                $size += \strlen((string) $x) + 8;
            }
            $out[] = $row;
            ++$n;
        }
        $q->closeCursor();
        if ($out) {
            $v->add('R', (string) gzdeflate(self::pack($out), 5));
            $s['rows'] += $n;
        }
        foreach ($pieces as [$id, $name, $len, $bin]) {
            for ($p = 0; $p < $len; $p += self::LONG) {
                $x = $this->db->rows("SELECT SUBSTRING(`$name`, ?, ?) FROM `$t` WHERE (`".implode('`,`', $pk).'`) = ('.implode(',', array_fill(0, \count($pk), '?')).')', [$p + 1, self::LONG, ...array_map(static fn (string $y) => base64_decode($y, true), $id)])[0][0] ?? '';
                $v->add('L', (string) gzdeflate(self::pack(['pk' => array_combine($pk, $id), 'column' => $name, 'at' => $p, 'data' => $bin ? base64_encode((string) $x) : $x]), 5));
            }
        }
        if ($size < self::ROWS && $n < 2000) {
            ++$s['table'];
            $s['after'] = null;
        }

        return false;
    }

    /** @param array<string, mixed> $s */
    private function files(array &$s, Vault $v): bool
    {
        if ('files' === $s['phase']) {
            $s['phase'] = 'file';
            $s['path'] = '';
            $s['at'] = 0;
        }
        if (null === $this->list) {
            $this->list = [];
            foreach (self::DIRS as $d) {
                array_push($this->list, ...array_filter(array_map(static fn (string $p) => substr($p, 1), Files::all($this->paths->data, '/'.$d)), self::validPath(...)));
            }
            sort($this->list, \SORT_STRING);
        }
        // In order, so that a new request knows where to continue. Files deleted in the meantime are left out
        foreach ($this->list as $i => $p) {
            if (strcmp($p, $s['path']) < 0 || ($p === $s['path'] && 0 === $s['at'])) {
                unset($this->list[$i]);
                continue;
            }
            $h = @fopen($this->paths->data.'/'.$p, 'rb');
            if (false === $h) {
                continue;
            }
            $size = (int) @filesize($this->paths->data.'/'.$p);
            $at = $p === $s['path'] ? $s['at'] : 0;
            fseek($h, $at);
            $data = (string) fread($h, self::FILE);
            fclose($h);
            $end = '' === $data || $at + \strlen($data) >= $size;
            $v->add('F', self::pack(['path' => $p, 'at' => $at, 'end' => $end])."\n".$data);
            $s['path'] = $p;
            $s['at'] = $end ? 0 : $at + \strlen($data);
            $s['files'] += $end ? 1 : 0;

            return false;
        }
        $v->add('E', self::pack(['frames' => $v->index, 'rows' => $s['rows'], 'files' => $s['files']]));

        return true;
    }

    public static function validPath(string $p): bool
    {
        // Exactly the names the workspace itself assigns; above all never a PHP file
        return 1 === preg_match('#^(?:avatars/(?:box-)?\d+\.jpg|note-images/\d+/[a-f0-9]+\.(?:jpg|png|gif|webp)|note-files/\d+/[a-f0-9]{24}|uploads/\d+/[a-f0-9]+(?:\.json)?)$#D', $p) && \strlen($p) < 200;
    }

    /** @param array<mixed> $x */
    private static function pack(array $x): string { return json_encode($x, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE); }
}
