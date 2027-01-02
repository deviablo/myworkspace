<?php

/*
 * A miniature web space for `php -S`: behaves like Apache with the rules from .htaccess, as far as the workspace needs them.
 * With PLAY_OPEN=1 .htaccess files have no effect, as with hosts that disabled them.
 * With PLAY_LEAK=1 it serves ordinary files without consulting the rules, as with hosts that put a fast server in front.
 */
$root = $_SERVER['DOCUMENT_ROOT'];
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH));
if (getenv('PLAY_LEAK') && is_file($root.$path) && !str_ends_with($path, '.php') && !str_contains($path, '/.')) {
    readfile($root.$path);

    return true;
}
$up = '';
if (!getenv('PLAY_OPEN') && str_contains((string) @file_get_contents($root.'/.htaccess'), 'public/$1') && !(str_ends_with($path, '/install.php') && is_file($root.$path))) {
    if (preg_match('#(^|/)\.(?!well-known/)#', $path) || preg_match('#^/system-[a-f0-9]{12}(/|$)#', $path)) {
        http_response_code(403);
        exit('Forbidden');
    }
    // If the request is already below it, only the rules there apply
    $path = preg_replace('#^/public(?=/|$)#', '', $path) ?: '/';
    $root .= '/public';
    $up = '/public';
    $_SERVER['REDIRECT_REDIRECT_REDIRECT_WORKSPACE_ROOT'] = '1';
}
$file = realpath($root.$path);
$rules = !getenv('PLAY_OPEN');
if (false === $file || !str_starts_with($file.'/', realpath($root).'/')) {
    $file = null;
}
$deny = static function (): never { http_response_code(403); exit('Forbidden'); };
if ($rules && null !== $file) {
    for ($d = is_dir($file) ? $file : dirname($file); str_starts_with($d.'/', realpath($root).'/'); $d = dirname($d)) {
        $h = (string) @file_get_contents($d.'/.htaccess');
        if (str_contains($h, 'Require all granted')) {
            break;
        }
        // Like Apache: a FilesMatch further up that allows index.php beats a lock without its own FilesMatch
        if (str_starts_with($h, 'Require all denied') && (str_contains($h, 'FilesMatch') || !str_ends_with($file, '/index.php'))) {
            $deny();
        }
    }
    if (preg_match('#(^|/)\.(?!well-known/)#', $path)) {
        $deny();
    }
}
$run = static function (string $f, string $name) use ($root): void {
    $_SERVER['SCRIPT_FILENAME'] = $f;
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $name;
    chdir(dirname($f));
    require $f;
};
if (null !== $file && is_file($file)) {
    if (!str_ends_with($file, '.php')) {
        if ('' === $up) {
            return false;
        }
        header('Content-Type: '.(['js' => 'text/javascript', 'css' => 'text/css', 'svg' => 'image/svg+xml', 'txt' => 'text/plain'][pathinfo($file, \PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
        readfile($file);

        return true;
    }
    if ($rules && is_file($root.'/.htaccess') && str_contains((string) file_get_contents($root.'/.htaccess'), 'FilesMatch') && !preg_match('#/(index|install)\.php$#D', $file)) {
        $deny();
    }
    $run($file, $up.$path);

    return true;
}
if (is_file($root.'/index.php') && ($rules || '/' === $path)) {
    $run($root.'/index.php', $up.'/index.php');

    return true;
}
http_response_code(404);
echo 'Not Found';
