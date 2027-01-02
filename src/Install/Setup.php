<?php

declare(strict_types=1);

namespace App\Install;

use App\Kernel;
use App\Security\Crypto;
use App\Service\Backup;
use App\System\Database;
use App\System\Files;
use App\System\Paths;
use App\System\Restore;
use App\System\Vault;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

final class Setup
{
    private const EXTENSIONS = ['sodium', 'intl', 'mbstring', 'pdo_mysql', 'openssl', 'ctype', 'iconv', 'zlib'];

    public function __construct(
        private readonly InstallState $state,
        public readonly Backup $backup,
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly SchemaUpdater $schema,
        #[Autowire('%kernel.environment%')] private readonly string $env,
    ) {}

    private function file(): string { return $this->state->paths->data.'/setup.json'; }

    /** @return array<string, mixed> */
    public function read(): array { return Files::json($this->file()) ?? []; }

    /** @param array<string, mixed> $x */
    public function write(array $x): void { Files::putJson($this->file(), $x + $this->read()); }


    public const COOKIE = 'ws_setup';
    /** No stranger should take over a forgotten upload. */
    public const HOURS = 2;

    /** Only the browser that started can continue. install.php registers it, on own servers claim() does. */
    public function mine(Request $r): bool
    {
        $c = $r->cookies->get(self::COOKIE);
        $owner = $this->read()['owner'] ?? null;

        return \is_string($owner) && \is_string($c) && hash_equals($owner, hash('sha256', $c));
    }

    public function taken(): bool { return \is_string($this->read()['owner'] ?? null); }

    /** A new upload restarts the clock: only someone with access to the files can do that */
    public function late(?int $now = null): bool
    {
        $f = $this->state->paths->base.'/current';

        return null !== $this->state->paths->base && ($now ?? time()) - (int) @filectime($f) > self::HOURS * 3600;
    }

    /** @return Cookie|null null if someone else was faster */
    public function claim(Request $r, string $mode): ?Cookie
    {
        $lock = Files::lock($this->state->paths->data.'/setup.lock', true);
        try {
            if ($this->taken()) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $this->write(['owner' => hash('sha256', $token), 'step' => 'check', 'mode' => 'restore' === $mode ? 'restore' : 'new']);

            return Cookie::create(self::COOKIE, $token, time() + 7 * 86400, '/', null, $r->isSecure(), true, false, Cookie::SAMESITE_LAX);
        } finally {
            null === $lock || flock($lock, \LOCK_UN);
        }
    }


    /** @return list<array{key: string, ok: bool, more: string}> */
    public function checks(Request $r): array
    {
        $missing = array_values(array_filter(self::EXTENSIONS, static fn ($e) => !\extension_loaded($e)));
        $local = 'dev' === $this->env || \in_array($r->getHost(), ['localhost', '127.0.0.1'], true);
        $p = $this->state->paths;
        try {
            Files::put($p->data.'/write.test', '1');
            @unlink($p->data.'/write.test');
            $write = true;
        } catch (\RuntimeException) {
            $write = false;
        }

        return [
            ['key' => 'php', 'ok' => [] === $missing, 'more' => implode(', ', $missing)],
            ['key' => 'https', 'ok' => $r->isSecure() || $local, 'more' => ''],
            ['key' => 'write', 'ok' => $write, 'more' => ''],
            ['key' => 'mail', 'ok' => $local || self::mail(), 'more' => ''],
        ];
    }

    private static function mail(): bool
    {
        foreach (['imap.gmx.net', 'imap.gmail.com'] as $h) {
            if ($c = @fsockopen('ssl://'.$h, 993, $no, $str, 4)) {
                fclose($c);

                return true;
            }
        }

        return false;
    }

    /**
     * Addresses where program and data would be reachable if the domain pointed to the wrong folder; the browser requests them.
     *
     * @return array{token: string, urls: list<string>}
     */
    public function probes(): array
    {
        $x = $this->read();
        $token = \is_string($x['probe'] ?? null) ? $x['probe'] : bin2hex(random_bytes(16));
        $this->write(['probe' => $token]);
        $p = $this->state->paths;
        $files = [$p->data.'/probe.txt'];
        if (null !== $p->base) {
            $files[] = $p->base.'/probe.txt';
        }
        $web = rtrim((string) realpath($p->web()), '/');
        $urls = [];
        foreach ($files as $f) {
            Files::put($f, $token, 0644);
            $f = (string) realpath($f);
            $urls[] = str_starts_with($f, $web.'/') ? substr($f, \strlen($web)) : '/'.basename(\dirname($f)).'/probe.txt';
        }

        return ['token' => $token, 'urls' => array_values(array_unique([...$urls, '/data/probe.txt', '/var/probe.txt', '/probe.txt']))];
    }

    /**
     * @param array<mixed> $answers what the browser received, the beginning of the text per address
     *
     * @return string|null message if something is exposed
     */
    public function probed(array $answers): ?string
    {
        $token = (string) ($this->read()['probe'] ?? '');
        $urls = $this->probes()['urls'];
        foreach ($urls as $u) {
            if (!\is_string($answers[$u] ?? null)) {
                return 'setup.probe_missing';
            }
            if ('' === $token || str_contains($answers[$u], $token)) {
                return 'setup.open';
            }
        }
        foreach ([$this->state->paths->data, (string) $this->state->paths->base] as $d) {
            '' === $d || @unlink($d.'/probe.txt');
        }

        return null;
    }


    public function connect(string $host, string $name, string $user, #[\SensitiveParameter] string $pass): ?string
    {
        if ('' === $host || '' === $name || '' === $user) {
            return 'setup.db_fields';
        }
        $socket = str_starts_with($host, '/');
        $port = 3306;
        if (!$socket && preg_match('/^(.+):(\d{1,5})$/D', $host, $m)) {
            [$host, $port] = [$m[1], (int) $m[2]];
        }
        if (!$socket && !preg_match('/^[a-z0-9._-]+$/iD', $host)) {
            return 'setup.db_host';
        }
        try {
            $pdo = new \PDO($socket ? "mysql:unix_socket=$host;dbname=$name;charset=utf8mb4" : "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) ?: [];
            // Our own aborted attempt counts as empty, a workspace that is set up does not
            $here = hash('sha256', (string) json_encode([$host, $port, $name, $user]));
            $mine = $here === ($this->read()['db'] ?? null);
            if ($tables && !$mine) {
                return \in_array('doctrine_migration_versions', $tables, true) && \in_array('note_shares', $tables, true) ? 'setup.db_used' : 'setup.db_not_empty';
            }
        } catch (\PDOException $e) {
            return match ((int) ($e->errorInfo[1] ?? $e->getCode())) {
                1045, 1044 => 'setup.db_login', 1049 => 'setup.db_name', default => 'setup.db_server',
            };
        }
        $maria = str_contains(strtolower($version), 'mariadb');
        // With some hosts MariaDB reports itself as "5.5.5-10.11.6-MariaDB"
        $version = (string) preg_replace('/^5\.5\.5-/', '', $version);
        $num = preg_match('/^(\d+)\.(\d+)/', $version, $m) ? (int) $m[1] * 100 + (int) $m[2] : 0;
        if ($num < ($maria ? 1005 : 800)) {
            return 'setup.db_old';
        }
        // Only digits and dots: what the database server says is about to be written to a settings file
        $server = (preg_match('/^\d+(?:\.\d+){1,2}/', $version, $m) ? $m[0] : '8.0').($maria ? '-MariaDB' : '');
        $url = \sprintf('mysql://%s:%s@%s/%s?%sserverVersion=%s&charset=utf8mb4', rawurlencode($user), rawurlencode($pass), $socket ? 'localhost' : $host.':'.$port, rawurlencode($name), $socket ? 'unix_socket='.rawurlencode($host).'&' : '', $server);
        // Double "%", otherwise Symfony takes it for a placeholder; rawurlencode already removed "$" and quotes
        $url = str_replace('%', '%%', $url);
        $old = Files::json($this->file())['secret'] ?? null;
        $secret = \is_string($old) ? $old : bin2hex(random_bytes(32));
        // Keep what someone added by hand (TRUSTED_PROXIES …)
        $more = array_filter(is_file($this->state->envFile()) ? (file($this->state->envFile()) ?: []) : [], static fn (string $l) => '' !== trim($l) && !preg_match('/^(?:APP_ENV|APP_DEBUG|APP_SECRET|DATABASE_URL)=/', $l));
        try {
            Files::put($this->state->envFile(), implode('', array_map(static fn (string $l) => rtrim($l)."\n", $more)).('prod' === $this->env ? "APP_ENV=prod\nAPP_DEBUG=0\n" : '')."APP_SECRET=$secret\nDATABASE_URL=\"$url\"\n");
            Crypto::createKey();
            // Nobody else should see inside on servers that do not separate their customers
            null === $this->state->paths->base || @chmod($this->state->paths->data, 0700);
        } catch (\RuntimeException) {
            return 'system.no_write';
        }
        $this->write(['db' => $here, 'secret' => $secret]);
        // A separate kernel, because this one does not know the new database
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $url;
        try {
            $k = new Kernel($this->env, 'dev' === $this->env);
            $k->boot();
            $schema = $k->getContainer()->get(SchemaUpdater::class);
            $schema instanceof SchemaUpdater && $schema->run();
            $k->shutdown();
        } catch (\Throwable) {
            return 'setup.db_tables';
        }

        return null;
    }


    /** @return array{done: bool, part: float, phase: string} */
    public function restore(?string $upload, #[\SensitiveParameter] string $password): array
    {
        $f = $this->state->paths->work().'/install.json';
        $until = microtime(true) + 6;
        if (null !== $upload) {
            $file = $this->backup->uploaded($upload);
            try {
                $key = Vault::PASSWORD === Vault::kind($file) && '' !== $password ? Vault::key((string) file_get_contents($file, false, null, 0, 31), $password) : throw new \RuntimeException('backup.wrong_password');
            } catch (\InvalidArgumentException) {
                throw new \RuntimeException('backup.unreadable');
            }
            Files::putJson($f, ['key' => base64_encode($key), 'phase' => 'check', 's' => (new Restore(null, $this->state->paths))->start($file)]);
        }
        $x = Files::json($f) ?? throw new \RuntimeException('backup.missing');
        $key = (string) base64_decode($x['key'], true);
        $r = new Restore('check' === $x['phase'] ? null : new Database(Database::url($this->db), $this->state->paths->program), $this->state->paths);
        if ('check' === $x['phase']) {
            if ($r->check($x['s'], $key, $until)) {
                if (!Restore::fits($x['s']['manifest'], $this->state->paths->program)) {
                    throw new \RuntimeException('backup.newer');
                }
                $x['phase'] = 'load';
                $x['s']['phase'] = 'check';
            }
        } elseif ('load' === $x['phase']) {
            if ($r->load($x['s'], $key, $until)) {
                $x['phase'] = 'migrate';
            }
        } else {
            $this->db->close();
            $this->schema->run();
            $this->em->clear();
            $this->db->executeStatement('UPDATE workspace SET last_cron_run = NULL');
            Files::remove($x['s']['file']);
            @unlink($f);

            return ['done' => true, 'part' => 1.0, 'phase' => 'load'];
        }
        Files::putJson($f, $x);

        return ['done' => false, 'part' => round($x['s']['offset'] / max(1, $x['s']['size']), 2), 'phase' => $x['phase']];
    }


    public function finish(): void
    {
        $p = $this->state->paths;
        $v = Paths::versionOf($p->program);
        if ('' !== $v) {
            Files::put($p->data.'/version', $v."\n");
        }
        $this->state->markInstalled();
        foreach ([$this->file(), $p->data.'/setup.lock', $p->work().'/install.json', ...(glob($p->work().'/upload-*') ?: [])] as $f) {
            @unlink($f);
        }
        // Sessions of other browsers that started the assistant: they may contain keys and backup codes
        foreach (glob($p->data.'/sessions/sess_*') ?: [] as $f) {
            basename($f) === 'sess_'.session_id() || @unlink($f);
        }
    }
}
