<?php

/*
 * Entry point of My Workspace. Lies in the domain's public folder and calls the running version, which is next to it or at the place
 * named in base.php. Contains as little as possible: this file must work even when a new version does not start.
 * install.php recognises it by the words "Einstieg in My Workspace" in its first 500 bytes.
 */
ini_set('display_errors', '0');
define('WORKSPACE_WEB', __DIR__);
// Does the domain point to this folder (most secure) or to the one above? When in doubt, assume the weaker one
define('WORKSPACE_LEVEL', defined('WORKSPACE_DIRECT') || preg_grep('/^(?:REDIRECT_)*WORKSPACE_ROOT$/D', array_keys($_SERVER))
    || preg_match('#/public/index\.php$#D', (string) ($_SERVER['SCRIPT_NAME'] ?? '')) || realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) === realpath(dirname(__DIR__)) ? 'normal' : 'high');
// "/public" does not belong in the address. Exactly one leading slash, otherwise the redirect would go to another server
if ('normal' === WORKSPACE_LEVEL && preg_match('#^/public(?:/+(.*))?$#Ds', (string) ($_SERVER['REQUEST_URI'] ?? ''), $m)) {
    header('Location: /'.ltrim($m[1] ?? '', '/\\'), true, 301);
    exit;
}
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __FILE__;
(static function (): void {
    $base = is_file(__DIR__.'/base.php') ? __DIR__.'/'.(require __DIR__.'/base.php') : dirname(__DIR__);
    $ok = static fn ($v): bool => is_string($v) && 1 === preg_match('/^[a-z0-9][a-z0-9.-]{0,60}$/iD', $v) && is_file($base.'/versions/'.$v.'/public/index.php');
    $v = trim((string) @file_get_contents($base.'/current'));
    // Uploaded by hand? Switch to the new version only once every file is there; until then the old one runs
    $was = trim((string) @file_get_contents($base.'/data/version'));
    if ($was !== $v && $ok($v)) {
        foreach (@file($base.'/versions/'.$v.'/FILES', FILE_IGNORE_NEW_LINES) ?: ['1 /'] as $line) {
            [$size, $path] = explode(' ', $line, 2);
            if (@filesize($base.'/versions/'.$v.$path) !== (int) $size) {
                $v = $was;
                break;
            }
        }
    }
    $job = is_file($f = $base.'/data/work/job.json') ? json_decode((string) @file_get_contents($f), true) : null;
    if (is_array($job)) {
        // During an update the old version responds. Only /_work and the cron job let the new one work too.
        $v = $job['home'] ?? $v;
        $new = $job['engine'] ?? $v;
        if ($new !== $v && preg_match('#^/(?:_work$|cron/)#', (string) strtok($_SERVER['REQUEST_URI'] ?? '', '?'))) {
            $GLOBALS['workspace_lock'] = $lock = @fopen($base.'/data/work/engine.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                http_response_code(503);
                header('Content-Type: application/json');
                header('Retry-After: 2');
                exit('{"active":true,"busy":true}');
            }
            // Record first, then call: if it crashes, the old version continues next time
            $mark = ($job['started'] ?? '').$job['step'];
            if ($ok($new) && @file_get_contents($base.'/data/work/engine-started') !== $mark && false !== file_put_contents($base.'/data/work/engine-started', $mark)) {
                $v = $new;
            } else {
                define('WORKSPACE_DIED', true);
            }
        }
    }
    if (!$ok($v)) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Retry-After: 30');
        exit("My Workspace: Program files are missing. Is the upload still running? / Programmdateien fehlen. Läuft das Hochladen noch?\n");
    }
    $GLOBALS['workspace_front'] = $base.'/versions/'.$v.'/public/index.php';
})();

return require $GLOBALS['workspace_front'];
