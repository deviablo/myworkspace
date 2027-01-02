<?php

declare(strict_types=1);

/*
 * The part of install.php that needs new PHP. bin/build-installer.php embeds it together with Host, Files, Zip, Package and Web.
 * Each request works for a few seconds and remembers how far it got. Only the browser that started can continue.
 */

namespace App\System;

if (!isset($T, $PROJECT, $LEAST, $WEB, $SINCE) || !\array_key_exists('OLD', get_defined_vars())) {
    exit;
}
/*CLASSES*/

Host::keepRunning(60);

/** @var array<string, string> $T */
$answer = static function (array $d): never {
    header('Content-Type: application/json');
    exit(json_encode($d));
};
$fail = static fn (string $key): never => $answer(['error' => $T[$key]]);
if (!isset($_SERVER['HTTP_X_SETUP'])) {
    $fail('failed');
}
// install.php is here, web is the domain's folder; usually the same
$here = __DIR__;
$web = $WEB;
$file = $here.'/setup-state.php';
$lock = @fopen($here.'/code-setup.php', 'r');
for ($i = 0; !$lock || !flock($lock, \LOCK_EX | \LOCK_NB); ++$i) {
    if (!$lock || $i > 20) {
        http_response_code(503);
        exit;
    }
    usleep(100_000);
}
// Read only once locked: two requests may have arrived at the same time
$state = ws_state($file);
$stale = null;
if (isset($state['upload']) && $state['upload'] !== $SINCE) {
    $stale = $state;
    $state = [];
}
$mine = \is_string($_COOKIE['ws_setup'] ?? null) ? hash('sha256', $_COOKIE['ws_setup']) : '';
if (isset($state['who']) && !hash_equals($state['who'], $mine)) {
    $fail('taken');
}
$save = static function (array $x) use (&$state, $file): void {
    $state = $x + $state;
    Files::put($file, "<?php exit; /*\n\n    Stand: ".base64_encode((string) json_encode($state))."\n\n*/\n");
};
$in = json_decode((string) file_get_contents('php://input', false, null, 0, 65536), true);
$in = \is_array($in) ? $in : [];
// Leftovers of an aborted attempt. Only where certainly nothing was ever set up
$drop = static function (?string $dir): void {
    if (null !== $dir && 1 === preg_match('/^system-[a-f0-9]{12}$/D', basename($dir)) && \is_array($had = @scandir($dir.'/data')) && !array_intersect($had, ['installed.lock', 'backups', 'avatars', 'note-images'])) {
        Files::remove($dir);
    }
};

if ('start' === ($in['act'] ?? '')) {
    if (!isset($state['who'])) {
        $left = \is_string($stale['base'] ?? null) ? $stale['base'] : null;
        $left === $OLD || $drop($left);
        $token = bin2hex(random_bytes(32));
        $save(['who' => hash('sha256', $token), 'upload' => $SINCE, 'old' => $OLD, 'mode' => 'restore' === ($in['mode'] ?? '') ? 'restore' : 'new']);
        setcookie('ws_setup', $token, ['expires' => time() + 7 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $HTTPS]);
    }
    $answer(['ok' => true]);
}
if (!isset($state['who'])) {
    $fail('failed');
}

$until = microtime(true) + 6;
$step = $state['step'] ?? 'fit';
$to = static function (string $step, array $x = []) use ($save, $answer): never { $save(['step' => $step] + $x); $answer(['step' => $step]); };
$base = $state['base'] ?? '';

try {
    switch ($step) {
        case 'fit':
            $free = Host::free($web);
            if (null !== $free && $free < 500_000_000) {
                $fail('space');
            }
            // Everything stays in the folder the person chose: something appearing next to it is easily taken for rubbish and deleted.
            // The name cannot be guessed.
            $base = $web.'/system-'.bin2hex(random_bytes(6));
            if (!@mkdir($base, 0755)) {
                $fail('write');
            }
            Files::put($base.'/.htaccess', Web::DENY, 0644);
            Files::put($base.'/BITTE-NICHT-LOESCHEN_DO-NOT-DELETE.txt', "Dieser Ordner IST dein Workspace: Programm, Daten, Schluessel und Sicherungen.\nOhne ihn ist alles weg.\n\nThis folder IS your workspace: program, data, keys and backups.\nWithout it everything is gone.\n", 0644);
            foreach (['data', 'versions'] as $d) {
                Files::dir($base.'/'.$d, 'data' === $d ? 0700 : 0755);
                Files::put($base.'/'.$d.'/.htaccess', Web::DENY, 0644);
            }
            $to('load', ['base' => $base, 'probe' => bin2hex(random_bytes(16))]);

        case 'load':
            if (is_file($here.'/program.dat')) {
                $to('sign', ['zip' => $here.'/program.dat']);
            }
            if ('' === $PROJECT) {
                $fail('no_zip');
            }
            $get = static function (string $f, string $range) use ($PROJECT): ?string {
                $url = rtrim($PROJECT, '/').'/'.$f;
                if (!str_starts_with($url, 'https://')) {
                    return null;
                }
                if (\function_exists('curl_init')) {
                    $c = curl_init($url);
                    curl_setopt_array($c, [\CURLOPT_RETURNTRANSFER => true, \CURLOPT_FOLLOWLOCATION => true, \CURLOPT_MAXREDIRS => 4, \CURLOPT_REDIR_PROTOCOLS_STR => 'https', \CURLOPT_RANGE => $range, \CURLOPT_TIMEOUT => 20, \CURLOPT_CONNECTTIMEOUT => 8, \CURLOPT_PROTOCOLS_STR => 'https', \CURLOPT_USERAGENT => 'My Workspace']);
                    $r = curl_exec($c);
                    $s = curl_getinfo($c, \CURLINFO_RESPONSE_CODE);

                    return \is_string($r) && (206 === $s || (200 === $s && str_starts_with($range, '0-'))) ? $r : null;
                }
                $r = @file_get_contents($url, false, stream_context_create(['http' => ['header' => 'Range: bytes='.$range, 'timeout' => 20, 'max_redirects' => 5, 'user_agent' => 'My Workspace']]));

                // After redirects the last response counts
                $s = array_values(preg_grep('#^HTTP/#', $http_response_header ?? []) ?: []);

                return \is_string($r) && (str_contains(end($s) ?: '', ' 206') || str_starts_with($range, '0-')) ? $r : null;
            };
            if (!isset($state['size'])) {
                $v = json_decode((string) $get('version.json', '0-65535'), true);
                if (!\is_array($v) || !\is_string($v['file'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,100}\.zip$/iD', $v['file']) || !\is_int($v['size'] ?? null) || $v['size'] > 300_000_000) {
                    $fail('offline');
                }
                $save(['file' => $v['file'], 'size' => $v['size']]);
            }
            $part = $base.'/data/package.zip';
            clearstatcache();
            $have = is_file($part) ? (int) filesize($part) : 0;
            while ($have < $state['size'] && microtime(true) < $until) {
                $d = $get($state['file'], $have.'-'.(min($have + 4_194_304, $state['size']) - 1));
                if (null === $d || '' === $d || \strlen($d) > $state['size'] - $have) {
                    $fail('offline');
                }
                if (\strlen($d) !== @file_put_contents($part, $d, \FILE_APPEND)) {
                    @unlink($part);
                    $fail('space');
                }
                $have += \strlen($d);
            }
            if ($have < $state['size']) {
                $answer(['step' => 'load', 'part' => $have / $state['size']]);
            }
            $to('sign', ['zip' => $part]);

        case 'sign':
            try {
                $p = Package::open($state['zip']);
                if (version_compare($p->info['version'], $LEAST, '<')) {
                    // Genuine but older than this file: someone may be trying to slip in a version with a known vulnerability
                    throw new \RuntimeException('update.damaged');
                }
                if (version_compare(\PHP_VERSION, $p->info['php'], '<')) {
                    $fail('failed');
                }
            } catch (\RuntimeException $x) {
                @unlink($base.'/data/package.zip');
                $save(['step' => 'load', 'size' => null]);
                $fail(\in_array($x->getMessage(), ['update.damaged', 'update.bad_names'], true) ? 'damaged' : 'unreadable');
            }
            $to('lock', ['version' => $p->info['version'], 'at' => 0]);

        case 'lock':
            // Many extensions: some servers deliver images or text files without applying the rules
            $names = ['probe.txt', 'versions/probe.txt', 'versions/index.php', 'data/.probe', ...array_map(static fn (string $x) => 'data/probe.'.$x, ['txt', 'json', 'log', 'jpg', 'key', 'wsb', 'zip'])];
            $places = array_map(static fn (string $f) => $base.'/'.$f, $names);
            $urls = array_map(static fn (string $f) => '/'.basename($base).'/'.$f, $names);
            $open = static function (array $got) use ($state): bool {
                foreach ($got as $g) {
                    if (\is_string($g) && str_contains($g, $state['probe'])) {
                        return true;
                    }
                }

                return false;
            };
            if (!isset($in['answers'])) {
                foreach ($places as $f) {
                    Files::put($f, str_ends_with($f, '.php') ? "<?php echo '".$state['probe']."';\n" : $state['probe'], 0644);
                }
                $answer(['step' => 'lock', 'probe' => $urls]);
            }
            // The server also requests itself; if it is not allowed to, the browser's result counts
            $own = [];
            foreach ($urls as $u) {
                $own[] = (string) @file_get_contents(($HTTPS ? 'https' : 'http').'://'.$HOST.$u, false, stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true], 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]), 0, 300);
                if ('' === end($own)) {
                    break;
                }
            }
            $bad = !\is_array($in['answers']) || \count($in['answers']) !== \count($urls) || $open([...$in['answers'], ...$own]);
            foreach ($places as $f) {
                @unlink($f);
            }
            // If the server delivers anything despite the lock, setup only continues with the domain on "public" (InstallController).
            // Nothing secret is stored there until then.
            $save(['must' => $bad]);
            $to('unpack');

        case 'unpack':
            $p = Package::open($state['zip']);
            $v = $state['version'];
            if (!is_dir($base.'/versions/'.$v)) {
                $next = $p->unpack($base.'/versions', (int) $state['at'], $until);
                if (null !== $next) {
                    $save(['at' => $next]);
                    $answer(['step' => 'unpack', 'part' => $next / max(1, $p->files())]);
                }
                $answer(['step' => 'unpack', 'part' => 0.99]);
            }
            Files::put($base.'/current', $v."\n", 0644);
            if (!isset($in['answers'])) {
                $pub = $web.'/public';
                Files::dir($pub, 0755);
                Files::put($pub.'/base.php', "<?php\n\n/* Where the program is, seen from the public folder */\nreturn ".var_export('../'.basename($base), true).";\n", 0644);
                if (!Web::publish($base.'/versions/'.$v.'/web', $pub, $until) || !Web::publish($base.'/versions/'.$v.'/root', $web, $until)) {
                    $answer(['step' => 'unpack', 'part' => 0.99]);
                }
                // If the web server rejects the rules, the site would be dead and this file already gone
                $answer(['step' => 'unpack', 'part' => 0.99, 'probe' => ['/robots.txt']]);
            }
            if (!\is_string($in['answers'][0] ?? null) || !str_contains($in['answers'][0], 'User-agent')) {
                $rules = (string) @file_get_contents($web.'/.htaccess');
                Files::put($web.'/.htaccess', (string) preg_replace('/# BEGIN My Workspace.*?# END My Workspace\n?/s', '', $rules), 0644);
                $fail('rules');
            }
            // The program itself continues. The database of an aborted attempt may be reused.
            $old = \is_string($state['old'] ?? null) && basename($state['old']) !== basename($base) ? $state['old'] : null;
            $had = null === $old ? [] : Files::json($old.'/data/setup.json') ?? [];
            Files::putJson($base.'/data/setup.json', ['owner' => $state['who'], 'mode' => $state['mode'], 'step' => 'check', 'locked' => true, 'must' => $state['must'] ?? false] + array_intersect_key($had, ['db' => 1]));
            $drop($old);
            foreach ([$state['zip'], $here.'/program.dat', $here.'/LIESMICH-README.txt', $SELF, $here.'/code-setup.php', $file, ...($here === $web || $PUBLIC ? [] : [$here.'/index.php'])] as $f) {
                @unlink($f);
            }
            for ($d = $here; $d !== $web && @rmdir($d); $d = \dirname($d));
            $answer(['next' => '/install']);
    }
} catch (\RuntimeException $x) {
    $fail(match ($x->getMessage()) { 'system.no_space' => 'space', 'system.no_write' => 'write', default => 'failed' });
}
$fail('failed');
