<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\System\Database;
use App\System\Files;
use App\System\Machine;
use App\System\Package;
use App\System\Paths;

/** A miniature web space: two versions side by side, separate data, public folder. The database is that of the tests. */
final class Site
{
    public readonly string $base;
    /** What the new version changes in the database; can simulate an error or crash */
    public ?\Closure $migrate = null;
    public ?\Closure $check = null;

    public function __construct(private readonly string $url)
    {
        $this->base = sys_get_temp_dir().'/ws-site-'.bin2hex(random_bytes(5));
        foreach (['1.0.0', '1.1.0'] as $v) {
            $this->version($v);
        }
        Files::put($this->base.'/current', '1.0.0');
        Files::put($this->base.'/data/version', '1.0.0');
        Files::put($this->base.'/data/installed.lock', '1');
        Files::put($this->base.'/data/keys/app.key', 'schluessel-eins');
        Files::put($this->base.'/data/avatars/1.jpg', str_repeat('bild', 200_000));
        Files::put($this->base.'/data/note-images/3/abc.png', 'notizbild');
        Files::put($this->base.'/data/note-files/3/'.str_repeat('a', 24), 'notizdatei');
        Files::put($this->base.'/public/index.php', 'einstieg 1.0.0');
    }

    public function version(string $v, string $dir = ''): string
    {
        $dir = '' === $dir ? $this->base.'/versions/'.$v : $dir;
        Files::put($dir.'/VERSION', $v);
        Files::put($dir.'/public/index.php', '<?php // '.$v);
        Files::put($dir.'/web/index.php', 'einstieg '.$v);
        Files::put($dir.'/web/build/app-'.$v.'.js', $v);
        foreach (glob(\dirname(__DIR__, 2).'/migrations/*.php') ?: [] as $m) {
            Files::put($dir.'/migrations/'.basename($m), (string) file_get_contents($m));
        }
        if ('1.0.0' !== $v) {
            Files::put($dir.'/migrations/Version20270101000000.php', '<?php // CREATE TABLE extras (id INT)');
        }

        return $dir;
    }

    public function paths(string $v = '1.0.0'): Paths { return Paths::of($this->base.'/versions/'.$v); }
    public function db(): Database { return new Database($this->url, $this->paths('1.0.0')->program, $this->paths('1.1.0')->program); }
    public function current(): string { return trim((string) file_get_contents($this->base.'/current')); }

    /** Without logs and backups */
    public function print(): string
    {
        $db = $this->db();
        $out = [];
        foreach ($db->existing() as $t) {
            $out[$t] = [$db->rows("CHECKSUM TABLE `$t` EXTENDED")[0][1], preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $db->rows("SHOW CREATE TABLE `$t`")[0][1])];
        }
        foreach (['avatars', 'note-images', 'note-files', 'uploads', 'keys'] as $d) {
            foreach (Files::all($this->base.'/data', '/'.$d) as $f) {
                if (!str_ends_with($f, 'backup.key')) {
                    $out[$f] = hash_file('sha256', $this->base.'/data'.$f);
                }
            }
        }

        return (string) json_encode($out);
    }

    /** A request from outside as the entry point routes it: the new version only works on its own steps */
    public function call(float $seconds = 5, bool $died = false): bool
    {
        $j = Machine::job($this->paths());
        if (null === $j) {
            return false;
        }
        $engine = $died ? $j['home'] : $j['engine'];
        $db = $this->db();
        (new Machine($this->paths($engine), $this->url, function (string $step) use ($db, $engine): void {
            if ('migrate' === $step && '1.1.0' === $engine) {
                $this->migrate ? ($this->migrate)($db) : $this->newColumn($db);
            }
            if ('check' === $step && $this->check) {
                ($this->check)();
            }
        }))->tick(microtime(true) + $seconds, $died);

        return null !== Machine::job($this->paths());
    }

    public function newColumn(Database $db): void
    {
        $db->pdo->exec('ALTER TABLE members ADD extra VARCHAR(20) DEFAULT NULL');
        $db->pdo->exec('CREATE TABLE extras (id INT PRIMARY KEY) ENGINE=InnoDB');
        $db->run('INSERT INTO doctrine_migration_versions (version) VALUES (?)', ['DoctrineMigrations\\Version20270101000000']);
    }

    /** @return int number of requests it took */
    public function finish(float $seconds = 5): int
    {
        for ($n = 1; $this->call($seconds); ++$n) {
            if ($n > 3000) {
                throw new \RuntimeException('Does not come to an end: '.json_encode(Machine::job($this->paths())));
            }
        }

        return $n;
    }

    /** @return array<string, mixed> */
    public function result(): array { return Files::json($this->base.'/data/result.json') ?? []; }

    /**
     * @param array<string, string> $extra further entries, name => content
     */
    public function package(string $v, array $extra = [], string $from = '1.0.0'): string
    {
        $dir = $this->version($v, $this->base.'/build-'.$v);
        $file = $this->base.'/my-workspace-'.$v.'.zip';
        $z = new \ZipArchive();
        $z->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $z->addFromString('my-workspace/package.json', (string) json_encode(['version' => $v, 'php' => '8.4', 'from' => $from, 'news' => ['de' => ['Neu'], 'en' => ['New']]]));
        foreach (Files::all($dir) as $f) {
            $z->addFile($dir.$f, 'my-workspace/versions/'.$v.$f);
        }
        foreach ($extra as $n => $c) {
            $z->addFromString($n, $c);
        }
        $z->close();
        Package::seal($file);

        return $file;
    }

    public function remove(): void { Files::remove($this->base); }
}
