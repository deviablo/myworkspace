<?php

/*
 * Entry point of My Workspace while the domain points to this folder and not to "public" inside it. During the installation it leads
 * to install.php. Afterwards .htaccess sends everything to "public", and this file is only the fallback.
 * install.php recognises this file by the words "Einstieg in My Workspace" in its first 500 bytes.
 */
(static function (): void {
    // Uploaded again while the domain already points to "public": this file has then overwritten the actual entry point
    if (is_file(__DIR__.'/base.php')) {
        $base = __DIR__.'/'.(require __DIR__.'/base.php');
        $v = trim((string) @file_get_contents($base.'/current'));
        $from = $base.'/versions/'.$v.'/web/index.php';
        if (preg_match('/^[a-z0-9][a-z0-9.-]{0,60}$/iD', $v) && is_file($from) && @copy($from, __DIR__.'/index.php.new') && @rename(__DIR__.'/index.php.new', __FILE__)) {
            function_exists('opcache_invalidate') && @opcache_invalidate(__FILE__, true);
            foreach (['program.dat', 'LIESMICH-README.txt', 'setup-state.php', 'code-setup.php', 'install.php'] as $n) {
                @unlink(__DIR__.'/'.$n);
            }
        }
        header('Cache-Control: no-store');
        header('Location: /');
        exit;
    }
    $base = is_file(__DIR__.'/public/base.php') ? __DIR__.'/public/'.(require __DIR__.'/public/base.php') : null;
    if (is_file(__DIR__.'/install.php') && (null === $base || !is_file($base.'/data/installed.lock'))) {
        header('Cache-Control: no-store');
        header('Location: install.php');
        exit;
    }
    if (null === $base || !is_file(__DIR__.'/public/index.php')) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        exit("My Workspace: Program files are missing. Please upload everything again. / Programmdateien fehlen. Bitte alles noch einmal hochladen.\n");
    }
})();
define('WORKSPACE_DIRECT', true);

return require __DIR__.'/public/index.php';
