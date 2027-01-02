<?php

declare(strict_types=1);

/*
 * Plays two built packages through completely, in fresh folders below the folder for temporary files:
 *   bin/dev.sh run php tests/Release/play.php <folder with the older package> <folder with the newer one>
 * Install with install.php (domain not on public), invite, back up, download, update, go back, move to an installation with the
 * domain on public, update that one by FTP; plus a web space that ignores the rules. The second one has functions disabled
 * that some hosts block. Every request has 128 MB and 30 seconds.
 */

use App\System\Files;
use App\System\Paths;
use OTPHP\TOTP;

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class Site
{
    /** @var resource */
    private $proc;
    /** @var array<string, string> */
    public array $cookies = [];
    public int $status = 0;
    public string $type = '';
    /** @var array<string, string> */
    public array $head = [];

    public function __construct(public readonly string $web, public readonly int $port, bool $open = false, bool $strict = false, bool $leak = false)
    {
        if (getenv('PLAY_APACHE') && !$open && !$leak) {
            $this->proc = proc_open([(string) getenv('PLAY_APACHE'), $web, (string) $port], [['file', '/dev/null', 'r'], ['file', $web.'.log', 'a'], ['file', $web.'.log', 'a']], $pipes) ?: throw new RuntimeException('Apache');
            for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); ++$i) {
                usleep(100_000);
            }

            return;
        }
        $env = ['PATH' => (string) getenv('PATH'), 'PHP_CLI_SERVER_WORKERS' => '4', 'TMPDIR' => sys_get_temp_dir()] + ($open ? ['PLAY_OPEN' => '1'] : []) + ($leak ? ['PLAY_LEAK' => '1'] : []);
        $cmd = [\PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'max_execution_time=30', '-d', 'variables_order=EGPCS', '-d', 'post_max_size=8M', '-d', 'disable_functions='.($strict ? 'set_time_limit,ignore_user_abort,disk_free_space,disk_total_space' : ''), '-S', '127.0.0.1:'.$port, '-t', $web, __DIR__.'/router.php'];
        $this->proc = proc_open($cmd, [['file', '/dev/null', 'r'], ['file', $web.'.log', 'a'], ['file', $web.'.log', 'a']], $pipes, $web, $env) ?: throw new RuntimeException('php -S');
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); ++$i) {
            usleep(100_000);
        }
    }

    public function stop(): void
    {
        if (!is_resource($this->proc)) {
            return;
        }
        // Including the worker processes
        $pid = proc_get_status($this->proc)['pid'];
        exec('pkill -9 -P '.$pid);
        proc_terminate($this->proc, 9);
        proc_close($this->proc);
        // Continue only once the last worker process has released the port
        for ($i = 0; $i < 100 && $h = @fsockopen('127.0.0.1', $this->port); ++$i) {
            fclose($h);
            usleep(50_000);
        }
    }

    /** @param array<string, string> $head */
    public function ask(string $method, string $url, string|array|null $body = null, array $head = []): string
    {
        $c = curl_init('http://127.0.0.1:'.$this->port.$url);
        $h = ['Accept-Language: de', 'Accept: '.($head['Accept'] ?? 'text/html')];
        foreach ($head as $k => $v) {
            $h[] = $k.': '.$v;
        }
        $this->head = [];
        curl_setopt_array($c, [\CURLOPT_CUSTOMREQUEST => $method, \CURLOPT_RETURNTRANSFER => true, \CURLOPT_TIMEOUT => 60, \CURLOPT_PATH_AS_IS => true, \CURLOPT_HTTPHEADER => $h,
            \CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => $k.'='.$v, array_keys($this->cookies), $this->cookies)),
            \CURLOPT_HEADERFUNCTION => function ($c, string $l): int {
                if (preg_match('/^set-cookie: ([^=]+)=([^;]*)/i', $l, $m)) {
                    if ('' === $m[2] || 'deleted' === $m[2]) {
                        unset($this->cookies[$m[1]]);
                    } else {
                        $this->cookies[$m[1]] = $m[2];
                    }
                } elseif (preg_match('/^([\w-]+): (.*?)\s*$/', $l, $m)) {
                    $this->head[strtolower($m[1])] = $m[2];
                }

                return strlen($l);
            }]);
        if (null !== $body) {
            curl_setopt($c, \CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }
        $r = (string) curl_exec($c);
        $this->status = curl_getinfo($c, \CURLINFO_RESPONSE_CODE);

        return $r;
    }

    /** @return array<string, mixed> */
    public function api(string $method, string $url, ?array $body = null, int $want = 200): array
    {
        for ($i = 0; ; ++$i) {
            $r = $this->ask($method, $url, null === $body ? null : (string) json_encode($body), ['X-Workspace' => '1', 'Content-Type' => 'application/json', 'Accept' => 'application/json']);
            if (503 === $this->status && isset($this->head['x-workspace-pause']) && $i < 200) {
                $this->ask('GET', '/_work');
                continue;
            }
            break;
        }
        ok($want === $this->status, "$method $url: $this->status statt $want ".substr($r, 0, 400));

        return json_decode($r, true) ?? [];
    }

    public function form(string $url, array $fields = []): string
    {
        $page = $this->ask('GET', $url);
        $token = preg_match('/name="_token" value="([^"]+)"/', $page, $m) ? $m[1] : '';
        $r = $this->ask('POST', $url, $fields + ['_token' => html_entity_decode($token)]);

        return in_array($this->status, [302, 303], true) ? $this->ask('GET', (string) preg_replace('#^https?://[^/]+#', '', $this->head['location'])) : $r;
    }

    public function upload(string $file, string $url = '/api/admin/system/upload/', array $head = ['X-Workspace' => '1']): string
    {
        $id = bin2hex(random_bytes(16));
        $h = fopen($file, 'rb');
        while ('' !== $d = (string) fread($h, 1 << 20)) {
            $at = ftell($h) - strlen($d);
            $r = $this->ask('PUT', $url.$id.'?at='.$at, $d, $head + ['Content-Type' => 'application/octet-stream']);
            ok(200 === $this->status, 'Uploading: '.$this->status.' '.$r);
        }

        return $id;
    }

    /** @return int number of requests until the end */
    public function work(): int
    {
        for ($n = 1; ; ++$n) {
            $r = json_decode($this->ask('GET', '/_work'), true);
            if (200 === $this->status && !($r['active'] ?? true)) {
                return $n;
            }
            ok($n < 400, 'Does not come to an end: '.json_encode($r));
            usleep(100_000);
        }
    }
}

function ok(bool $x, string $say): void
{
    if (!$x) {
        fwrite(\STDERR, "\nERROR: $say\n");
        throw new RuntimeException($say);
    }
}
function say(string $s): void { echo '  ✓ '.$s."\n"; }
function heading(string $html): string { return preg_match('#<h1[^>]*>(.*?)</h1>#s', $html, $m) ? html_entity_decode($m[1]) : ''; }

// With "short" as the third argument only parts C and D: uploading into different folders, in under a minute
[, $one, $two, $short] = $argv + [1 => '', '', ''];
[$v1, $v2] = array_map(static fn (string $d): string => json_decode((string) file_get_contents($d.'/version.json'), true)['version'], [$one, $two]);
$see = Paths::label(...);
$one = (string) realpath($one);
$two = (string) realpath($two);
$zip = static fn (string $d): string => (glob($d.'/my-workspace-*.zip') ?: throw new RuntimeException('No package in '.$d))[0];
$plus = (int) (getenv('PLAY_PLUS') ?: ('short' === $short ? 20 : 0));
$dir = sys_get_temp_dir().'/ws-play'.($plus ?: '');
Files::remove($dir);
// PLAY_DB and PLAY_DB_NEW: other ports, e.g. to move from an old database to a new one
$ports = array_fill_keys(['a', 'c'], (int) (getenv('PLAY_DB') ?: 3307)) + ['b' => (int) (getenv('PLAY_DB_NEW') ?: 3307)];
$link = static fn (int $port): PDO => new PDO('mysql:host=127.0.0.1;charset=utf8mb4;port='.$port, 'workspace', 'workspace', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$db = $link($ports['a']);
$dbNew = $link($ports['b']);
foreach ('short' === $short ? ['c'] : ['a', 'b', 'c'] as $x) {
    $on = 'b' === $x ? $dbNew : $db;
    $on->exec("DROP DATABASE IF EXISTS play_$x");
    $on->exec("CREATE DATABASE play_$x CHARACTER SET utf8mb4");
}
$sites = [];
// Leftovers of an aborted run would otherwise answer in its place
foreach (range(8111 + $plus, 8120 + $plus) as $p) {
    !@fsockopen('127.0.0.1', $p) || throw new RuntimeException('Port '.$p.' is still in use.');
}

/** Each code is valid only once; several are needed here within the same minute */
$code = static function (string $secret) use ($db, $dbNew): string {
    foreach (['a', 'b', 'c'] as $x) {
        $on = 'b' === $x ? $dbNew : $db;
        if ($on->query("SHOW TABLES FROM play_$x LIKE 'members'")->fetchColumn()) {
            $on->exec("UPDATE play_$x.members SET totp_step = 0");
        }
    }

    return TOTP::createFromSecret($secret)->now();
};

$load = static function (string $zip, string $to): string {
    Files::dir($to, 0755);
    exec('cd '.escapeshellarg($to).' && unzip -qo '.escapeshellarg($zip), $o, $code);
    ok(0 === $code, 'unzip');

    return $to.'/workspace';
};
$inner = static function (string $zip, string $to) use ($load): void {
    exec('cd '.escapeshellarg($to).' && unzip -q '.escapeshellarg($load($zip, $to.'/loaded').'/program.dat'), $o, $code);
    ok(0 === $code, 'program.dat');
};
$setup = static function (Site $s, string $mode = 'new', string $sub = '') use ($dir): array {
    $here = $s->web.$sub;
    $self = str_replace('%2F', '/', rawurlencode($sub)).'/install.php';
    $made = static fn (): array => [glob(dirname($s->web).'/system-*'), glob($s->web.'/system-*'), glob($s->web.'/public')];
    $before = $made();
    $page = $s->ask('GET', $self.'?begin='.$mode);
    file_put_contents($dir.'/page.js', preg_match('#<script>(.*?)</script>#s', $page, $m) ? $m[1] : 'missing(');
    exec('node --check '.escapeshellarg($dir.'/page.js').' 2>&1', $out, $bad);
    ok(0 === $bad, 'Script in install.php: '.implode(' ', $out));
    $post = static fn (array $d): array => json_decode($s->ask('POST', $self, (string) json_encode($d), ['X-Setup' => '1', 'Content-Type' => 'application/json']), true) ?? ['status' => $s->status];
    ok(isset($post(['act' => 'step'])['error']), 'Nothing may work before the start');
    ok($before === $made(), 'Nothing may be created before the start');
    ok(['ok' => true] === $post(['act' => 'start', 'mode' => $mode]), 'Start');
    $mine = $s->cookies;
    $s->cookies = [];
    ok(str_contains($post(['act' => 'step'])['error'] ?? '', 'anderen Browser') && str_contains($post(['act' => 'start'])['error'] ?? '', 'anderen Browser') && str_contains($s->ask('GET', $self), 'anderen Browser'), 'Another browser cannot interfere');
    ok(!str_contains($s->ask('GET', substr($self, 0, -11).'setup-state.php'), 'Stand:'), 'The state must not be readable');
    $s->cookies = $mine;
    $d = ['act' => 'step'];
    for ($n = 1; ; ++$n) {
        ok($n < 300, 'install.php does not come to an end');
        $r = $post($d);
        if (isset($r['next']) || isset($r['error'])) {
            return $r + ['calls' => $n];
        }
        $d = ['act' => 'step'] + (isset($r['probe']) ? ['answers' => array_map(static fn (string $u) => substr($s->ask('GET', $u), 0, 300), $r['probe'])] : []);
    }
};
$connect = static function (Site $s, string $name) use ($ports): string {
    $s->form('/install', ['host' => '127.0.0.1:'.$ports[substr($name, -1)], 'name' => $name, 'user' => 'workspace', 'pass' => 'wrong']);

    return heading($s->form('/install', ['host' => '127.0.0.1:'.$ports[substr($name, -1)], 'name' => $name, 'user' => 'workspace', 'pass' => 'workspace']));
};
$sealed = static function (Site $s, string $base) use ($one, $v1): void {
    $n = '/'.basename($base);
    $secret = [trim((string) file_get_contents($base.'/data/keys/app.key')), 'DATABASE_URL', 'APP_SECRET', 'Kernel'];
    foreach (['', $n, '/public'.$n, '/public/..'.$n, '/..'.$n, '/build/../..'.$n, '/%2e%2e'.$n, '/..'] as $p) {
        foreach (['/data/.env.local', '/data/keys/app.key', '/data/keys/backup.key', '/data/setup.json', '/data/log/prod.log', '/versions/'.$v1.'/.env', '/versions/'.$v1.'/src/Kernel.php', '/versions/1.0.0/config/services.yaml', '/versions/1.0.0/bin/console', '/current', '/public/base.php', '/base.php', '/.htaccess', '/setup-state.php', '/install.php'] as $f) {
            $r = $s->ask('GET', $p.$f);
            foreach ($secret as $x) {
                ok('' === $x || !str_contains($r, $x), "$p$f is readable");
            }
            ok(200 !== $s->status || !str_starts_with($r, '<?php'), "$p$f shows source code");
        }
    }
};
$login = static function (Site $s, string $login, string $pw, string $totp) use ($code): void {
    $s->cookies = [];
    $page = $s->ask('GET', '/login');
    preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
    $s->ask('POST', '/login', ['login' => $login, 'password' => $pw, '_csrf_token' => $m[1] ?? '']);
    $page = $s->ask('GET', '/login/confirm');
    $page = $s->ask('GET', '/login/confirm');
    preg_match('/name="_csrf_token" value="([^"]+)"/', $page, $m);
    preg_match('/<form method="post" action="([^"]+)"/', $page, $a);
    $s->ask('POST', $a[1] ?? '/login/confirm', ['code' => $code($totp), '_csrf_token' => $m[1] ?? '']);
    ok($login === ($s->api('GET', '/api/account')['login'] ?? ''), 'Signing in as '.$login);
};

try {
    $loaded = $load($zip($one), $dir.'/loaded');
    if ('short' === $short) {
        goto short;
    }
    echo "A  Domain not pointing to public, set up with install.php\n";
    $a = $dir.'/a/htdocs';
    mkdir($a, 0755, true);
    ok(['LIESMICH-README.txt', 'index.php', 'install.php', 'program.dat'] === array_values(array_diff(scandir($loaded) ?: [], ['.', '..'])), 'Content of the ZIP');
    foreach (['LIESMICH-README.txt', 'index.php', 'install.php'] as $f) {
        copy($loaded.'/'.$f, $a.'/'.$f);
    }
    file_put_contents($a.'/.htaccess', "AddHandler application/x-httpd-php84 .php\n");
    $sites[] = $s = new Site($a, 8111 + $plus);
    ok('Willkommen' === heading($s->ask('GET', '/install.php')), 'Welcome');
    $s->ask('GET', '/');
    ok(302 === $s->status && 'install.php' === $s->head['location'], 'The bare domain leads there too');
    file_put_contents($a.'/index.html', 'Baustelle');
    ok(str_contains($s->ask('GET', '/install.php'), 'index.html') && !is_file($a.'/setup-state.php'), 'Another website is recognised');
    unlink($a.'/index.html');
    $r = $setup($s);
    ok(str_contains($r['error'] ?? '', 'program.dat'), 'Without package and project page: '.json_encode($r));
    say('without a package it says what is missing');
    unlink($a.'/setup-state.php');
    exec('rm -rf '.escapeshellarg($a).'/system-*');
    $bad = (string) file_get_contents($loaded.'/program.dat');
    $half = substr($bad, 0, 5_000_000);
    $bad[1_000_000] = chr(ord($bad[1_000_000]) ^ 1);
    foreach (['verändert' => $bad, 'nicht vollständig' => $half] as $why => $x) {
        file_put_contents($a.'/program.dat', $x);
        $r = $setup($s);
        ok(str_contains($r['error'] ?? '', $why), 'Changed package: '.json_encode($r));
        unlink($a.'/setup-state.php');
        exec('rm -rf '.escapeshellarg($a).'/system-* '.escapeshellarg($a.'/public'));
    }
    say('a changed or half uploaded program is refused');
    copy($loaded.'/program.dat', $a.'/program.dat');
    $r = $setup($s);
    ok(isset($r['next']), 'install.php: '.json_encode($r));
    $base = (glob($a.'/system-*', \GLOB_ONLYDIR) ?: [''])[0];
    ok(['htdocs', 'htdocs.log'] === array_values(array_diff(scandir($dir.'/a') ?: [], ['.', '..'])), 'Nothing is created next to the chosen folder');
    ok(is_file($base.'/BITTE-NICHT-LOESCHEN_DO-NOT-DELETE.txt'), 'Note in the folder');
    ok(is_file($base.'/current') && !glob($a.'/{install.php,setup-state.php,code-setup.php,program.dat,LIESMICH*}', \GLOB_BRACE), 'Program next to it, installation files gone');
    ok(str_starts_with((string) file_get_contents($a.'/.htaccess'), 'AddHandler'), 'Own rules stay');
    say('everything is in the chosen folder, install.php is gone ('.$r['calls'].' requests)');

    ok('Datenbank' === heading($s->ask('GET', $r['next'])), 'On to the database: '.heading($s->ask('GET', '/install')));
    $keep = $s->cookies;
    $s->cookies = [];
    ok('Schon begonnen' === heading($s->ask('GET', '/install')), 'A stranger only sees that somebody has already started');
    $s->cookies = $keep;
    ok('Dein Zugang' === $connect($s, 'play_a'), 'Database');
    $page = $s->form('/install', ['name' => 'Anna Berg', 'login' => 'anna', 'password' => 'anna-passwort-123']);
    ok('Authenticator-App' === heading($page), 'Access: '.heading($page));
    preg_match('#<code>([A-Z2-7 ]+)</code>#', $page, $m);
    $secret = str_replace(' ', '', $m[1]);
    ok('Notfallcodes' === heading($s->form('/install', ['code' => TOTP::createFromSecret($secret)->now()])), 'Authenticator app');
    ok('Dein Workspace' === heading($s->form('/install')), 'Codes');
    $page = $s->form('/install', ['accent' => '#0f766e', 'state' => 'Bayern']);
    ok('Läuft von selbst' === heading($page), 'Colour');
    preg_match('#/cron/[a-f0-9]{32}#', $page, $m);
    $cron = $m[0];
    ok(str_contains($s->ask('GET', '/install/cron-status'), 'false'), 'Waiting');
    $s->ask('GET', $cron);
    ok(str_contains($s->ask('GET', '/install/cron-status'), 'true'), 'First call recognised');
    ok('Wie sicher soll es sein?' === heading($s->form('/install')), 'Cronjob');
    $page = $s->form('/install', ['level' => 'high']);
    ok(str_contains($page, 'zeigt noch auf den bisherigen Ordner') && str_contains($page, '…/htdocs<b>/public</b>'), 'Not switched yet');
    ok(str_contains($s->ask('GET', '/install/level-status'), 'false'), 'Level');
    ok('Alles bereit' === heading($s->form('/install', ['level' => 'normal'])), 'Normal security');
    $s->form('/install');
    ok('anna' === $s->api('GET', '/api/account')['login'], 'Signed in right away');
    $page = $s->ask('GET', '/calendar');
    preg_match_all('#/build/[^"]+#', $page, $m);
    ok(count($m[0]) >= 2, 'Interface included');
    foreach ($m[0] as $f) {
        $s->ask('GET', $f);
        ok(200 === $s->status, $f);
    }
    say('set up and signed in right away');
    $s->ask('GET', '/install');
    ok(404 === $s->status, 'The assistant is closed');
    copy($loaded.'/install.php', $a.'/install.php');
    $page = $s->ask('GET', '/install.php?begin=new');
    ok('Schon eingerichtet' === heading($page) && !is_file($a.'/install.php') && !is_file($a.'/setup-state.php'), 'install.php no longer sets anything up');
    $sealed($s, $base);
    say('program, keys, backups and settings cannot be reached from outside');
    // The address never contains "public", and the same installation also works when the domain points directly there
    $s->ask('GET', '/public/calendar');
    ok(301 === $s->status && str_ends_with($s->head['location'], '/calendar') && !str_contains($s->head['location'], 'public'), 'Redirect without /public: '.($s->head['location'] ?? ''));
    $s->ask('GET', '/public//example.org/x');
    ok(301 === $s->status && '/example.org/x' === $s->head['location'], 'Not to other servers: '.($s->head['location'] ?? ''));
    $x = $s->api('GET', '/api/admin/status');
    ok('normal' === $x['level'] && 'htdocs' === $x['folder'] && !$x['open'], 'Normal level: '.json_encode($x));
    $sites[] = $t = new Site($a.'/public', 8119 + $plus);
    $t->cookies = $s->cookies;
    ok('high' === $t->api('GET', '/api/admin/status')['level'], 'Highest level');
    // Everything uploaded again, this time to "public" because the domain points there: the entry point repairs itself
    foreach (['/', '/install.php'] as $first) {
        exec('cp '.escapeshellarg($loaded).'/* '.escapeshellarg($a.'/public'));
        // PHP caches the old entry point for this long
        sleep(3);
        $page = $t->ask('GET', $first);
        ok('/' === $first ? 302 === $t->status : 'Schon eingerichtet' === heading($page), 'Uploaded to public: '.$t->status);
        $t->ask('GET', '/');
        ok('anna' === ($t->api('GET', '/api/account')['login'] ?? '') && !glob($a.'/public/{install.php,program.dat,LIESMICH*}', \GLOB_BRACE), 'Keeps running and is tidied up');
    }
    $t->ask('GET', $m[0][0]);
    ok(200 === $t->status, 'Interface');
    $sealed($t, $base);
    $t->stop();
    say('both security levels work with the same installation');

    $anna = $s->cookies;
    $link = (string) parse_url($s->api('POST', '/api/admin/invitations', ['name' => 'Lukas Meyer', 'login' => 'lukas'])['link'], \PHP_URL_PATH);
    $s->cookies = [];
    ok('Hallo Lukas' === heading($s->ask('GET', $link)), 'Invitation');
    $s->form($link);
    $page = $s->form($link, ['password' => 'lukas-passwort-1']);
    preg_match('#<code>([A-Z2-7 ]+)</code>#', $page, $m);
    $s->form($link, ['code' => TOTP::createFromSecret(str_replace(' ', '', $m[1]))->now()]);
    ok('Alles bereit' === heading($s->form($link)), 'Invitation finished');
    $s->form($link);
    ok('lukas' === $s->api('GET', '/api/account')['login'], 'Lukas is signed in');
    $lukas = $s->cookies;
    say('second person invited and signed in');

    $s->cookies = $anna;
    $note = $s->api('POST', '/api/notes', ['title' => 'Vor dem Update']);
    $confirm = static function () use (&$s, $secret, $code): void { $s->api('POST', '/api/account/confirm', ['code' => $code($secret)]); };
    $s->cookies = $lukas;
    $s->api('POST', '/api/admin/system/export', ['password' => 'umzug-passwort-1'], 403);
    $s->cookies = $anna;
    $confirm();
    $id = $s->api('POST', '/api/admin/system/export', ['password' => 'umzug-passwort-1'])['id'];
    while (!$s->api('POST', '/api/admin/system/export/step')['done']);
    $file = $dir.'/umzug.backup';
    file_put_contents($file, $s->ask('GET', '/api/admin/system/export/'.$id));
    ok(200 === $s->status && filesize($file) > 10_000 && !str_contains((string) file_get_contents($file), 'Vor dem Update'), 'Downloaded and encrypted');
    say('backup downloaded, '.round(filesize($file) / 1024).' KB, encrypted');

    file_put_contents($dir.'/bad.zip', $bad);
    $up = $s->upload($dir.'/bad.zip');
    ok(str_contains($s->api('POST', '/api/admin/system/update/inspect', ['upload' => $up], 422)['error'], 'beschädigt'), 'Damaged package');
    $up = $s->upload($zip($one));
    ok(str_contains($s->api('POST', '/api/admin/system/update/inspect', ['upload' => $up], 422)['error'], 'nicht neuer'), 'Same version');
    $s->cookies = $lukas;
    $s->api('GET', '/api/admin/system', null, 403);
    $s->cookies = $anna;
    // Also just the program from it, in case the browser already unpacked the ZIP
    $up = $s->upload($load($zip($two), $dir.'/loaded2').'/program.dat');
    ok($see($v2) === $see($s->api('POST', '/api/admin/system/update/inspect', ['upload' => $up])['version'] ?? ''), 'program.dat as update');
    $up = $s->upload($zip($two));
    ok($see($v2) === $see($s->api('POST', '/api/admin/system/update/inspect', ['upload' => $up])['version']), 'New package');
    for ($n = 1; !$s->api('POST', '/api/admin/system/update/install', ['upload' => $up])['started']; ++$n);
    $s->ask('GET', '/_work');
    $seen = false;
    for ($i = 0; $i < 60 && !$seen; ++$i) {
        $r = $s->ask('GET', '/calendar');
        $seen = 503 === $s->status && 'Gleich geht es weiter' === heading($r);
        // A stranger sends nonsense requests in between: this must not abort the update
        $s->ask('GET', '/cron/x:80');
        $s->ask('GET', '/_work');
    }
    ok($seen, 'Others see the page “Back in a moment”');
    $m = $s->work();
    $info = $s->api('GET', '/api/admin/system');
    ok($see($v2) === $see($info['version']) && $info['result']['ok'], 'Update: '.json_encode($info));
    ok('new' === $db->query('SELECT t FROM play_a.probe_new')->fetchColumn(), 'Database adjusted');
    ok('Vor dem Update' === $db->query('SELECT title FROM play_a.notes')->fetchColumn(), 'Note still there');
    $s->ask('GET', '/calendar');
    ok(200 === $s->status, 'Calendar after the update');
    $sealed($s, $base);
    say("updated from $v1 to $v2 ($n requests to unpack, $m afterwards), sign-in and data kept");

    $s->api('POST', '/api/notes', ['title' => 'Nach dem Update']);
    $confirm();
    $s->api('POST', '/api/admin/system/update/back');
    $s->work();
    $login($s, 'anna', 'anna-passwort-123', $secret);
    $info = $s->api('GET', '/api/admin/system');
    ok($see($v1) === $see($info['version']) && $info['result']['ok'], 'Back: '.json_encode($info));
    ok(!$db->query("SHOW TABLES FROM play_a LIKE 'probe_new'")->fetchColumn() && ['Vor dem Update'] === $db->query('SELECT title FROM play_a.notes')->fetchAll(\PDO::FETCH_COLUMN), 'State before the update');
    say("back to $v1, database as before the update");

    // The server is killed again and again in the middle of the work
    $db->exec('INSERT INTO play_a.notes (title, body, created_at, updated_at, owner_id) SELECT CONCAT(\'Notiz \', seq), CONCAT('.implode(', ', array_map(static fn (int $i) => 'SHA2(seq * 100 + '.$i.', 512)', range(1, 40))).'), NOW(), NOW(), 1 FROM play_a.seq_1_to_30000');
    $db->exec("INSERT INTO play_a.notes (title, body, created_at, updated_at, owner_id) SELECT CONCAT('Riesig ', seq), REPEAT('ä', 5000000), NOW(), NOW(), 1 FROM play_a.seq_1_to_3");
    $people = static fn (): array => $db->query('SELECT * FROM play_a.members ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    $state = static fn (): string => (string) json_encode([$db->query('CHECKSUM TABLE play_a.notes EXTENDED')->fetchAll(\PDO::FETCH_NUM), hash('sha256', serialize($people()))]);
    $diff = static function (array $a, array $b): string {
        $out = [];
        foreach ($a as $i => $r) {
            foreach ($r as $k => $x) {
                if ($x !== ($b[$i][$k] ?? null)) {
                    $out[] = $r['login'].'.'.$k.(preg_match('/^(totp_step|code_|last_active)/', $k) ? ' '.$x.' → '.($b[$i][$k] ?? '-') : '');
                }
            }
        }

        return implode(', ', $out);
    };
    $storm = static function (int $kills) use (&$sites, &$s, $a, $plus): int {
        for ($i = 0; $i < $kills; ++$i) {
            $c = curl_init('http://127.0.0.1:'.(8111 + $plus).'/_work');
            $m = curl_multi_init();
            curl_setopt_array($c, [\CURLOPT_RETURNTRANSFER => true]);
            curl_multi_add_handle($m, $c);
            for ($t = microtime(true) + random_int(30, 1800) / 1000; microtime(true) < $t; usleep(5000)) {
                curl_multi_exec($m, $on);
            }
            $keep = $s->cookies;
            $s->stop();
            curl_multi_close($m);
            $sites = array_filter($sites, static fn ($x) => $x !== $s);
            $sites[] = $s = new Site($a, 8111 + $plus);
            $s->cookies = $keep;
        }

        return $s->work();
    };
    $before = $state();
    $was = $people();
    $confirm();
    $up = $s->upload($zip($two));
    // Our own confirmation uses up a code, and that counter is part of the checksum. Nothing else may have changed.
    if (getenv('PLAY_PROOF')) {
        sleep(31);
        $confirm();
    }
    ok(in_array(preg_replace('/ \d+ → \d+/', '', $diff($was, $people())), ['', 'anna.totp_step'], true), 'Confirming changes more than the counter: '.$diff($was, $people()));
    if (getenv('PLAY_PROOF')) {
        fwrite(\STDERR, 'Evidence: '.$diff($was, $people()).', same checksum: '.var_export($before === $state(), true)."\n");
        exit;
    }
    [$before, $was] = [$state(), $people()];
    while (!$s->api('POST', '/api/admin/system/update/install', ['upload' => $up])['started']);
    $n = $storm(25);
    $v = trim((string) file_get_contents($base.'/current'));
    ok($before === $state(), 'After the update with crashes the data has changed: '.$before.' '.$state().' '.$diff($was, $people()));
    ok(($v2 === $v) === (bool) $db->query("SHOW TABLES FROM play_a LIKE 'probe_new'")->fetchColumn(), 'Program and database do not match: '.$v);
    say('database of '.round((int) $db->query("SELECT SUM(data_length) FROM information_schema.tables WHERE table_schema = 'play_a'")->fetchColumn() / 1e6)." MB, update killed 25 times: then $v runs, all data the same");
    if ($v1 === $v) {
        $s->api('GET', '/api/account');
        $confirm();
        $up = $s->upload($zip($two));
        while (!$s->api('POST', '/api/admin/system/update/install', ['upload' => $up])['started']);
        $s->work();
        ok($v2 === trim((string) file_get_contents($base.'/current')) && $before === $state(), 'Second attempt');
    }
    $s->api('POST', '/api/notes', ['title' => 'Danach']);
    $confirm();
    $after = $state();
    $s->api('POST', '/api/admin/system/update/back');
    $n = $storm(25);
    $v = trim((string) file_get_contents($base.'/current'));
    ok(($v1 === $v ? $before : $after) === $state(), "Back with crashes: $v runs, but the data does not match");
    ok(($v2 === $v) === (bool) $db->query("SHOW TABLES FROM play_a LIKE 'probe_new'")->fetchColumn(), 'Back: program and database do not match: '.$v);
    ok(!$db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'play_a' AND table_name REGEXP '^(new|old|_|tmp)'")->fetchColumn(), 'Leftovers in the database');
    say("going back killed 25 times: then $v runs with exactly its data");
    foreach (glob($base.'/data/log/*') ?: [] as $f) {
        ok(!preg_match('/Allowed memory|Maximum execution/', (string) file_get_contents($f)), 'Not enough memory or time');
    }
    ok(!preg_match('/Allowed memory|Maximum execution/', (string) file_get_contents($a.'.log')), 'Not enough memory or time');

    $s->cookies = $anna;
    $s->ask('GET', '/api/account', null, ['X-Workspace' => '1']);
    if (200 !== $s->status) {
        $login($s, 'anna', 'anna-passwort-123', $secret);
    }
    $confirm();
    $notes = $db->query('CHECKSUM TABLE play_a.notes EXTENDED')->fetchAll(\PDO::FETCH_NUM)[0][1];
    $id = $s->api('POST', '/api/admin/system/export', ['password' => 'umzug-passwort-1'])['id'];
    for ($n = 1; !$s->api('POST', '/api/admin/system/export/step')['done']; ++$n);
    $h = fopen($file, 'wb');
    $c = curl_init('http://127.0.0.1:'.(8111 + $plus).'/api/admin/system/export/'.$id);
    curl_setopt_array($c, [\CURLOPT_FILE => $h, \CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => $k.'='.$v, array_keys($s->cookies), $s->cookies))]);
    curl_exec($c);
    fclose($h);
    clearstatcache();
    say('downloaded with a large database: '.round(filesize($file) / 1e6)." MB in $n requests");

    // The new version uploaded over the old files as in an installation: the workspace keeps running and explains the update
    $new = $load($zip($two), $dir.'/loaded2');
    foreach (['', '/workspace'] as $sub) {
        Files::dir($a.$sub, 0755);
        exec('cp '.escapeshellarg($new).'/* '.escapeshellarg($a.$sub));
        ok('anna' === ($s->api('GET', '/api/account')['login'] ?? ''), 'Keeps running despite new files');
        $page = $s->ask('GET', $sub.'/install.php');
        ok('Schon eingerichtet' === heading($page) && str_contains($page, 'href="/settings/system"'), 'Explains the update: '.heading($page));
        ok(!is_file($a.$sub.'/install.php') && !is_file($a.$sub.'/program.dat') && !is_dir($a.'/workspace'), 'Tidied up');
        ok('anna' === ($s->api('GET', '/api/account')['login'] ?? ''), 'Keeps running afterwards');
    }
    say('new version uploaded over the old files: keeps running and explains how to update');

    echo "B  Move to a new web space, domain on public, package by FTP\n";
    mkdir($dir.'/b');
    $inner($zip($one), $dir.'/b');
    $base = $dir.'/b/my-workspace';
    $sites[] = $s = new Site($base.'/public', 8112 + $plus, strict: true);
    ok('Willkommen' === heading($s->form('/')) || 'Willkommen' === heading($s->ask('GET', '/install')), 'Welcome');
    $page = $s->form('/install', ['restore' => '1']);
    ok('Dein Webspace passt' === heading($page), heading($page));
    preg_match_all('/data-url="([^"]+)"/', $page, $m);
    $got = [];
    foreach ($m[1] as $u) {
        $got[$u] = substr($s->ask('GET', $u), 0, 200).' ';
    }
    ok('Datenbank' === heading($s->form('/install', ['probe' => $got])), 'Blocked from outside');
    ok('Deine Sicherung' === $connect($s, 'play_b'), 'Database');
    preg_match('/name="_token" value="([^"]+)"/', $s->ask('GET', '/install'), $m);
    $head = ['X-Setup' => $m[1], 'Content-Type' => 'application/json'];
    $id = $s->upload($file, '/install/upload/', $head);
    $s->ask('POST', '/install/restore', (string) json_encode(['upload' => $id, 'password' => 'falsches-passwort']), $head);
    ok(422 === $s->status, 'Wrong password');
    $r = json_decode($s->ask('POST', '/install/restore', (string) json_encode(['upload' => $id, 'password' => 'umzug-passwort-1']), $head), true);
    for ($n = $kills = 1; !($r['done'] ?? false); ++$n) {
        ok($n < 400 && 200 === $s->status, 'Restoring: '.$s->status.' '.json_encode($r));
        while ($kills <= 20) {
            ++$kills;
            $c = curl_init('http://127.0.0.1:'.(8112 + $plus).'/install/restore');
            curl_setopt_array($c, [\CURLOPT_POSTFIELDS => '{}', \CURLOPT_RETURNTRANSFER => true, \CURLOPT_TIMEOUT_MS => random_int(40, 1500), \CURLOPT_HTTPHEADER => ['X-Setup: '.$head['X-Setup'], 'Content-Type: application/json'],
                \CURLOPT_COOKIE => implode('; ', array_map(static fn ($k, $v) => $k.'='.$v, array_keys($s->cookies), $s->cookies))]);
            curl_exec($c);
            $keep = $s->cookies;
            $s->stop();
            $sites = array_filter($sites, static fn ($x) => $x !== $s);
            $sites[] = $s = new Site($base.'/public', 8112 + $plus, strict: true);
            $s->cookies = $keep;
        }
        $r = json_decode($s->ask('POST', '/install/restore', '{}', $head), true);
    }
    ok('Läuft von selbst' === heading($s->ask('GET', '/install')), 'After restoring: '.heading($s->ask('GET', '/install')));
    ok('Alles wieder da' === heading($s->form('/install')), 'Finished');
    $s->form('/install');
    $login($s, 'anna', 'anna-passwort-123', $secret);
    ok($notes === $dbNew->query('CHECKSUM TABLE play_b.notes EXTENDED')->fetchAll(\PDO::FETCH_NUM)[0][1], 'Notes changed by the move');
    ok(2 === (int) $dbNew->query('SELECT COUNT(*) FROM play_b.members')->fetchColumn(), 'Data moved');
    $sealed($s, $base);
    say("move killed ".($kills - 1)." times on the way");
    say('moved: people, accounts and notes are there, signing in as before');

    mkdir($dir.'/neu');
    $inner($zip($two), $dir.'/neu');
    $new = $dir.'/neu/my-workspace';
    exec('cp -r '.escapeshellarg($new.'/versions/'.$v2).' '.escapeshellarg($base.'/versions/'));
    $s->ask('GET', '/cron/'.trim((string) file_get_contents($base.'/data/keys/cron.secret')));
    ok(200 === $s->status && is_dir($base.'/versions/'.$v2), 'The cron job leaves a version alone that is still arriving');
    copy($new.'/current', $base.'/current');
    rename($base.'/versions/'.$v2.'/vendor/autoload.php', $dir.'/fehlt');
    ok($see($v1) === $see($s->api('GET', '/api/admin/system')['version']), 'Half uploaded, the old one keeps running');
    say('half uploaded by FTP: the old version keeps running');
    rename($dir.'/fehlt', $base.'/versions/'.$v2.'/vendor/autoload.php');
    exec('cp -r '.escapeshellarg($new.'/public/.').' '.escapeshellarg($base.'/public/'));
    $s->ask('GET', '/calendar');
    $s->work();
    $info = $s->api('GET', '/api/admin/system');
    ok($see($v2) === $see($info['version']) && 'new' === $dbNew->query('SELECT t FROM play_b.probe_new')->fetchColumn(), 'By FTP: '.json_encode($info));
    ok((bool) array_filter($info['backups'], static fn ($x) => 'update' === $x['kind']), 'Backed up before');
    say('complete: backed up first, then switched');

    short:
    echo "C  Web space that ignores the access rules\n";
    $c = $dir.'/c/htdocs';
    mkdir($c, 0755, true);
    exec('cp '.escapeshellarg($loaded).'/* '.escapeshellarg($c));
    $sites[] = $open = new Site($c, 8113 + $plus, open: true);
    $r = $setup($open);
    ok(str_contains($r['error'] ?? '', '.htaccess'), 'Without any rules: '.json_encode($r));
    ok(is_file($c.'/install.php') && !glob($c.'/system-*/data/{keys,.env.local}', \GLOB_BRACE), 'Nothing secret');
    $open->stop();
    say('without working rules it says so before anything secret is created');
    Files::remove($c);
    mkdir($c, 0755, true);
    exec('cp '.escapeshellarg($loaded).'/* '.escapeshellarg($c));
    $sites[] = $s = new Site($c, 8114 + $plus, leak: true);
    $r = $setup($s);
    ok(isset($r['next']), 'Leaking web space: '.json_encode($r));
    ok('Ein Schritt noch' === heading($s->ask('GET', '/install')) && 'Ein Schritt noch' === $connect($s, 'play_c'), 'Switch first: '.heading($s->ask('GET', '/install')));
    $base = (glob($c.'/system-*', \GLOB_ONLYDIR) ?: [''])[0];
    ok(!is_file($base.'/data/.env.local') && !is_dir($base.'/data/keys'), 'Nothing secret before');
    $sites[] = $t = new Site($c.'/public', 8118 + $plus, leak: true);
    $t->cookies = $s->cookies;
    ok('Datenbank' === heading($t->ask('GET', '/install')), 'It goes on after switching');
    ok('Dein Zugang' === $connect($t, 'play_c'), 'Database');
    $sealed($t, $base);
    say('if the server serves blocked files, it only goes on after switching to “public”');

    echo "D  Uploaded with the folder “workspace”\n";
    foreach (['/workspace', '/my-workspace-1.0.0 (1)/workspace'] as $i => $sub) {
        $d = $dir.'/d'.$i.'/htdocs';
        $load($zip($one), $d.dirname($sub));
        $sites[] = $s = new Site($d, 8115 + $plus + $i);
        $self = str_replace('%2F', '/', rawurlencode($sub)).'/install.php';
        file_put_contents($d.'/index.html', 'Meine Website');
        ok(str_contains($page = $s->ask('GET', $self), 'eigene Adresse') && str_contains($page, 'index.html'), 'Next to another website');
        unlink($d.'/index.html');
        mkdir($d.'/blog');
        touch($d.'/blog/login.php');
        ok(str_contains($s->ask('GET', $self), 'eigene Adresse') && str_contains($s->ask('GET', $self), 'blog'), 'Next to other folders');
        Files::remove($d.'/blog');
        copy($zip($one), $d.'/my-workspace-1.0.0.zip');
        $r = $setup($s, 'new', $sub);
        ok(isset($r['next']), 'Subfolder: '.json_encode($r));
        ok(!is_dir($d.'/'.explode('/', $sub)[1]) && is_file($d.'/index.php') && 1 === count(glob($d.'/system-*', \GLOB_ONLYDIR) ?: []), 'Tidied up');
        $s->ask('GET', $r['next']);
        ok('Datenbank' === heading($s->ask('GET', '/install')), 'Continues at the address of the domain');
    }
    say('then runs at the address of the domain, the folder is gone');
    $was = glob($d.'/system-*', \GLOB_ONLYDIR) ?: [];
    exec('cp '.escapeshellarg($loaded).'/* '.escapeshellarg($d));
    $s->cookies = [];
    $s->ask('GET', '/');
    ok('Willkommen' === heading($s->ask('GET', '/install.php')), 'Starts at install.php again');
    $r = $setup($s);
    ok(isset($r['next']) && 1 === count($now = glob($d.'/system-*', \GLOB_ONLYDIR) ?: []) && $now !== $was, 'Started again, the old attempt is gone: '.json_encode($r));
    $first = $s->ask('GET', $r['next']);
    $was = $s->status;
    $page = $s->ask('GET', '/install');
    ok('Datenbank' === heading($page), 'New attempt: '.$was.' '.json_encode($s->head).' '.$s->status.' '.heading($page).' '.substr(strip_tags($first.$page), 0, 600));
    say('aborted and uploaded again: starts over and clears the old attempt away');
    // Forgotten: nobody can start it after the deadline, but uploading again makes it possible
    $l = $dir.'/l/htdocs';
    mkdir($l, 0755, true);
    exec('cp '.escapeshellarg($loaded).'/* '.escapeshellarg($l));
    $all = (string) file_get_contents($l.'/install.php');
    file_put_contents($l.'/install.php', str_replace('$SINCE > 7200', '$SINCE > 1', $all, $n));
    ok(1 === $n, 'Time limit');
    $sites[] = $s = new Site($l, 8120 + $plus);
    sleep(3);
    ok(str_contains($s->ask('GET', '/install.php'), 'zwei Stunden') && str_contains(json_decode($s->ask('POST', '/install.php', '{"act":"start"}', ['X-Setup' => '1']), true)['error'] ?? '', 'zwei Stunden') && !is_file($l.'/setup-state.php'), 'Too late');
    file_put_contents($l.'/install.php', $all);
    ok('Willkommen' === heading($s->ask('GET', '/install.php')), 'Uploaded again');
    say('after two hours nobody can start it, uploaded again it works');
    $d = $dir.'/d2/htdocs';
    $load($zip($one), $d.'/a/b/c');
    $sites[] = $s = new Site($d, 8117 + $plus);
    ok(str_contains($s->ask('GET', '/a/b/c/workspace/install.php'), 'nicht tiefer'), 'Too deep');
    say('nested too deep, it says where the folder belongs');
    echo "All good.\n";
} finally {
    foreach ($sites as $s) {
        $s->stop();
    }
}
