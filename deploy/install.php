<?php
/*
 * Sets up My Workspace: upload the folder "workspace" (or just its contents) to the domain's folder and open this file in the browser.
 * It checks that the program in program.dat is complete, puts it into a locked subfolder and then deletes itself.
 *
 * Up to the PHP version check, only syntax that old PHP understands is allowed. Everything newer is in the text at the end.
 * bin/build-release.sh builds the finished file.
 */
@ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

// The domain's folder: this one or, if "workspace" was uploaded as a whole, the one above. Some unpacking tools add
// another folder around it, hence up to three levels
$SUB = trim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$WEB = __DIR__;
$UP = '' === $SUB ? array() : array_reverse(explode('/', $SUB));
foreach ($UP as $n) {
    $WEB = null !== $WEB && count($UP) < 4 && $n === basename($WEB) ? dirname($WEB) : null;
}

// Already set up and the files were uploaded again: only explain how to update, and clean up.
// Uploaded to "public" because the domain points there: the folder above is meant
$PUBLIC = '' === $SUB && is_file(__DIR__.'/base.php') && 'public' === basename(__DIR__);
if ($PUBLIC) {
    $WEB = dirname(__DIR__);
}
$OLD = null !== $WEB && is_file($WEB.'/public/base.php') ? $WEB.'/public/'.(include $WEB.'/public/base.php') : null;
$DONE = null !== $OLD && file_exists($OLD) && (is_file($OLD.'/data/installed.lock') || !is_array(@scandir($OLD.'/data')));
// Otherwise the setup was aborted and starts over with the new files
if ($DONE) {
    foreach (array('program.dat', 'LIESMICH-README.txt', 'setup-state.php', 'code-setup.php', basename(__FILE__)) as $n) {
        @unlink(__DIR__.'/'.$n);
    }
    if (__DIR__ !== $WEB && !$PUBLIC) {
        @unlink(__DIR__.'/index.php');
        for ($d = __DIR__; $d !== $WEB && @rmdir($d); $d = dirname($d));
    }
}

$PROJECT = /*PROJECT*/'';
$LEAST = /*LEAST*/'0';
$SELF = __FILE__;
$TEXTS = array(
    'de' => array(
        'title' => 'Installation', 'welcome' => 'Willkommen', 'lead' => 'In wenigen Minuten ist dein Workspace fertig.', 'go' => 'Los geht’s', 'restore' => 'Aus einer Sicherung wiederherstellen',
        'again' => 'Erneut prüfen',
        'late' => 'Zu deiner Sicherheit lässt sich die Installation nur zwei Stunden nach dem Hochladen starten. Lade die Dateien noch einmal hoch und öffne diese Seite dann wieder.',
        'taken' => 'Diese Installation wurde schon in einem anderen Browser begonnen. Mach dort weiter, unter genau derselben Adresse. Warst du das nicht? Dann lösch alle Dateien in diesem Ordner und lade sie neu hoch.',
        'done' => 'Schon eingerichtet', 'done_lead' => 'Neue Version? Zieh die heruntergeladene ZIP-Datei unter Einstellungen, System in das Feld „Update“. Deine Daten bleiben erhalten.', 'done_go' => 'Zum Update',
        'not_yet' => 'Da fehlt noch etwas',
        'moment' => 'Einen Moment …', 's_fit' => 'Dein Webspace passt', 's_load' => 'Programm holen', 's_sign' => 'Echtheit prüfen', 's_lock' => 'Von außen gesperrt', 's_unpack' => 'Entpacken',
        'php' => 'Stell beim Anbieter PHP 8.4 oder neuer ein. Zurzeit läuft hier PHP %s.', 'ext' => 'Aktiviere beim Anbieter diese PHP-Erweiterungen: %s.', 'https' => 'Aktiviere beim Anbieter ein Zertifikat für die Domain und öffne diese Seite dann mit https://.',
        'root' => 'Lade den Ordner „workspace“ direkt in den Ordner, auf den deine Domain oder Subdomain zeigt, nicht tiefer.', 'full' => 'Hier liegt schon eine Website („%s“). Lösch sie oder nimm eine eigene Subdomain für den Workspace.',
        'beside' => 'Deine Domain hat schon eine Website („%1$s“). Der Workspace braucht eine eigene Adresse: Leg im Kundenmenü eine Subdomain an, die auf den Ordner „%2$s“ zeigt, und öffne dort /install.php.',
        'write' => 'Der Workspace darf hier nichts speichern. Gib dem Ordner beim Anbieter Schreibrechte.',
        'no_zip' => 'Neben „install.php“ fehlt die Datei „program.dat“. Lade alle Dateien aus dem Ordner „workspace“ hoch und versuch es noch einmal.', 'offline' => 'Neben „install.php“ fehlt die Datei „program.dat“, und die Projektseite antwortet nicht. Lade alle Dateien aus dem Ordner „workspace“ hoch und versuch es noch einmal.',
        'damaged' => 'Die Datei „program.dat“ ist nicht vollständig oder wurde verändert. Lade sie noch einmal hoch. Eingerichtet wurde nichts.', 'unreadable' => 'Die Datei „program.dat“ ist nicht vollständig. Lade sie noch einmal hoch.', 'space' => 'Auf dem Webspace ist nicht genug Platz frei.',
        'rules' => 'Dein Webspace verträgt die Regeln in „.htaccess“ nicht. Frag deinen Anbieter nach „AllowOverride“ und „mod_rewrite“.', 'failed' => 'Das hat nicht geklappt. Bitte versuch es noch einmal.',
    ),
    'en' => array(
        'title' => 'Installation', 'welcome' => 'Welcome', 'lead' => 'Your workspace will be ready in a few minutes.', 'go' => 'Let’s go', 'restore' => 'Restore from a backup',
        'again' => 'Check again',
        'late' => 'For your safety the installation can only be started within two hours after the upload. Upload the files again, then reopen this page.',
        'taken' => 'This installation was already started in another browser. Continue there, at exactly the same address. Wasn’t that you? Then delete all files in this folder and upload them again.',
        'done' => 'Already set up', 'done_lead' => 'New version? Drag the downloaded ZIP file into the field “Update” under Settings, System. Your data stays.', 'done_go' => 'Go to the update',
        'not_yet' => 'Something is still missing',
        'moment' => 'One moment …', 's_fit' => 'Your web space is suitable', 's_load' => 'Get the program', 's_sign' => 'Check authenticity', 's_lock' => 'Locked from outside', 's_unpack' => 'Unpack',
        'php' => 'Set PHP 8.4 or newer with your provider. PHP %s is running here at the moment.', 'ext' => 'Enable these PHP extensions with your provider: %s.', 'https' => 'Activate a certificate for the domain with your provider, then open this page with https://.',
        'root' => 'Upload the folder “workspace” directly into the folder your domain or subdomain points to, not deeper.', 'full' => 'There is already a website here (“%s”). Delete it or use a separate subdomain for the workspace.',
        'beside' => 'Your domain already has a website (“%1$s”). The workspace needs its own address: create a subdomain in the customer menu that points to the folder “%2$s” and open /install.php there.',
        'write' => 'The workspace cannot store anything here. Give the folder write access with your provider.',
        'no_zip' => 'The file “program.dat” is missing next to “install.php”. Upload all files from the folder “workspace” and try again.', 'offline' => 'The file “program.dat” is missing next to “install.php”, and the project page does not respond. Upload all files from the folder “workspace” and try again.',
        'damaged' => 'The file “program.dat” is incomplete or was changed. Please upload it again. Nothing was installed.', 'unreadable' => 'The file “program.dat” is incomplete. Please upload it again.', 'space' => 'There is not enough free space on the web space.',
        'rules' => 'Your web space does not accept the rules in “.htaccess”. Ask your provider about “AllowOverride” and “mod_rewrite”.', 'failed' => 'That did not work. Please try again.',
    ),
);
$lang = isset($_GET['lang']) ? $_GET['lang'] : (isset($_COOKIE['ws_lang']) ? $_COOKIE['ws_lang'] : (isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? substr(strtolower($_SERVER['HTTP_ACCEPT_LANGUAGE']), 0, 2) : 'de'));
$lang = 'de' === $lang ? 'de' : 'en';
$T = $TEXTS[$lang];
$HOST = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
$LOCAL = 1 === preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/D', $HOST);
$HTTPS = (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS']) || (isset($_SERVER['SERVER_PORT']) && '443' === (string) $_SERVER['SERVER_PORT']) || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO']);
setcookie('ws_lang', $lang, 0, '/');

/* Returns the list of problems, empty = all good */
function ws_problems($T, $local, $https, $web, $sub)
{
    $out = array();
    if (PHP_VERSION_ID < 80400) {
        $out[] = sprintf($T['php'], PHP_VERSION);
    }
    $missing = array();
    foreach (array('sodium', 'intl', 'mbstring', 'pdo_mysql', 'openssl', 'ctype', 'iconv', 'zlib', 'json') as $e) {
        if (!extension_loaded($e)) {
            $missing[] = $e;
        }
    }
    if ($missing) {
        $out[] = sprintf($T['ext'], implode(', ', $missing));
    }
    if (!$https && !$local) {
        $out[] = $T['https'];
    }
    if (null === $web) {
        $out[] = $T['root'];

        return $out;
    }
    // If the folder "workspace" sits next to other content, the rules would affect that too, so it needs its own address
    if ('' !== $sub && !is_file($web.'/public/base.php')) {
        $top = current(explode('/', $sub));
        foreach (@scandir($web) ?: array() as $n) {
            if ('.' !== $n[0] && $n !== $top && !preg_match('/^(cgi-bin|logs?|stats|usage|robots\.txt|favicon\.ico|my-workspace-.*\.zip|public|system-[a-f0-9]{12})$/iD', $n)
                && !('index.php' === $n && false !== strpos((string) @file_get_contents($web.'/index.php', false, null, 0, 500), 'Einstieg in My Workspace'))) {
                $out[] = sprintf($T['beside'], $n, $sub);

                return $out;
            }
        }
    }
    // In the middle of the setup our own files are already here
    foreach (is_file(__DIR__.'/code-setup.php') ? array() : (@scandir($web) ?: array()) as $n) {
        if ('index.php' === $n && false !== strpos((string) @file_get_contents($web.'/index.php', false, null, 0, 500), 'Einstieg in My Workspace')) {
            continue;
        }
        if (preg_match('/^(index|default|home)\.[a-z0-9]+$/iD', $n) || preg_match('/^(wp-config\.php|wp-admin|composer\.json|versions|data)$/iD', $n) || ('public' === strtolower($n) && !is_file($web.'/public/base.php') && count((array) @scandir($web.'/public')) > 2)) {
            $out[] = '' === $sub ? sprintf($T['full'], $n) : sprintf($T['beside'], $n, $sub);
            break;
        }
    }
    if (!is_writable($web) || !is_writable(__DIR__) || !is_writable(__FILE__)) {
        $out[] = $T['write'];
    }

    return $out;
}

/* The state is kept in a PHP file that outputs nothing when requested over the web */
function ws_state($f)
{
    return preg_match('/Stand: ([A-Za-z0-9+\/=]+)/', (string) @file_get_contents($f), $m) ? (array) json_decode((string) base64_decode($m[1]), true) : array();
}

$PROBLEMS = $DONE ? array() : ws_problems($T, $LOCAL, $HTTPS, $WEB, $SUB);
if (!$DONE && !$PROBLEMS) {
    // The installation belongs to the browser that starts it, and it can only be started shortly after the upload, so that no stranger takes
    // over a forgotten one. A new upload restarts the clock, because only someone with access to the files can do that.
    $SINCE = (int) @filectime(__FILE__);
    $STATE = ws_state(__DIR__.'/setup-state.php');
    if (isset($STATE['upload']) && $SINCE !== $STATE['upload']) {
        $STATE = array();
    }
    if (isset($STATE['who'])) {
        if (!isset($_COOKIE['ws_setup']) || !is_string($_COOKIE['ws_setup']) || hash('sha256', $_COOKIE['ws_setup']) !== $STATE['who']) {
            $PROBLEMS[] = $T['taken'];
        }
    } elseif (time() - $SINCE > 7200) {
        $PROBLEMS[] = $T['late'];
    }
}
if ('POST' === $_SERVER['REQUEST_METHOD']) {
    if ($DONE || $PROBLEMS) {
        header('Content-Type: application/json');
        exit(json_encode(array('error' => $DONE ? $T['done'] : $PROBLEMS[0])));
    }
    require ws_engine();
    exit;
}

/* Writes the newer part next to the code; it does nothing when requested directly */
function ws_engine()
{
    $f = __DIR__.'/code-setup.php';
    $src = substr(file_get_contents(__FILE__), __COMPILER_HALT_OFFSET__);
    if (!is_file($f) || file_get_contents($f) !== $src) {
        file_put_contents($f.'.tmp', $src);
        rename($f.'.tmp', $f);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($f, true);
        }
    }

    return $f;
}

$e = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
$begin = !$DONE && !$PROBLEMS && isset($_GET['begin']);
$mode = isset($_GET['begin']) && 'restore' === $_GET['begin'] ? 'restore' : 'new';
$dots = $DONE ? 0 : ('restore' === $mode ? 7 : 10);
?><!DOCTYPE html>
<html lang="<?php echo $lang; ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex"><title><?php echo $e($T['title']); ?></title>
<style>/*CSS*/</style></head>
<body><nav><?php foreach (array('de' => 'Deutsch', 'en' => 'English') as $l => $n) {
    echo '<a href="?lang='.$l.(isset($_GET['begin']) ? '&amp;begin='.$mode : '').'" lang="'.$l.'"'.($l === $lang ? ' aria-current="true"' : '').'>'.$n.'</a>';
} ?></nav>
<main>
<?php if ($DONE) { ?>
<h1><?php echo $e($T['done']); ?></h1><p><?php echo $e($T['done_lead']); ?></p>
<div class="foot"><a class="btn" href="/settings/system"><?php echo $e($T['done_go']); ?></a></div>
<?php } elseif ($PROBLEMS) { ?>
<h1><?php echo $e($T['not_yet']); ?></h1>
<ul><?php foreach ($PROBLEMS as $p) { echo '<li class="bad"><i></i><span>'.$e($p).'</span></li>'; } ?></ul>
<div class="foot"><a class="btn" href=""><?php echo $e($T['again']); ?></a></div>
<?php } elseif (!$begin) { ?>
/*ICON*/
<h1><?php echo $e($T['welcome']); ?></h1><p><?php echo $e($T['lead']); ?></p>
<form method="get"><input type="hidden" name="lang" value="<?php echo $lang; ?>"><div class="foot"><button class="btn" name="begin" value="new"><?php echo $e($T['go']); ?></button></div><button class="more" name="begin" value="restore"><?php echo $e($T['restore']); ?></button></form>
<?php } else { ?>
<section id="run"><h1><?php echo $e($T['moment']); ?></h1>
<ul aria-live="polite"><?php foreach (array('fit', 'load', 'sign', 'lock', 'unpack') as $s) { echo '<li data-s="'.$s.'"><i></i><span>'.$e($T['s_'.$s]).'</span></li>'; } ?></ul>
<p class="err" role="alert" hidden></p><div class="foot" hidden><button class="btn" type="button"><?php echo $e($T['again']); ?></button></div></section>
<script>
(function () {
  var S = ['fit', 'load', 'sign', 'lock', 'unpack'], run = document.getElementById('run'), failed = <?php echo json_encode($T['failed']); ?>, mode = <?php echo json_encode($mode); ?>;
  function post(d) { return fetch(location.pathname + '?lang=<?php echo $lang; ?>', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Setup': '1' }, body: JSON.stringify(d) }).then(function (r) { return r.json() }) }
  function say(el, t) { var p = el.querySelector('.err'); p.textContent = t; p.hidden = !t }
  function show(step, part) {
    var at = S.indexOf(step)
    run.querySelectorAll('li').forEach(function (l, i) { l.className = i < at ? 'ok' : i === at ? 'now' : ''; l.querySelector('span').dataset.part = i === at && part ? Math.round(part * 100) + ' %' : '' })
  }
  // Blocked from outside? The browser really requests the addresses
  function probe(urls) { return Promise.all(urls.map(function (u) { return fetch(u, { cache: 'no-store', credentials: 'omit' }).then(function (r) { return r.text() }).then(function (t) { return t.slice(0, 300) }, function () { return '' }) })) }
  function go(d, bad) {
    say(run, ''); run.querySelector('.foot').hidden = true
    post(d).then(function (r) {
      if (r.error) throw r
      if (r.next) { S.push('x'); show('x'); location.replace(r.next); return }
      show(r.step, r.part)
      if (r.probe) return probe(r.probe).then(function (a) { go({ act: 'step', answers: a }) })
      go({ act: 'step' })
    }).catch(function (r) {
      // Briefly interrupted: retry a few times on its own
      if (!r.error && (bad = (bad || 0) + 1) < 6) return setTimeout(function () { go(d, bad) }, 1500)
      say(run, r.error || failed); run.querySelector('.foot').hidden = false
    })
  }
  function begin() {
    say(run, ''); run.querySelector('.foot').hidden = true; show('fit')
    post({ act: 'start', mode: mode }).then(function (r) { if (r.error) throw r; go({ act: 'step' }) }).catch(function (r) { say(run, r.error || failed); run.querySelector('.foot').hidden = false })
  }
  run.querySelector('button').addEventListener('click', begin)
  begin()
})()
</script>
<?php } ?>
</main><div class="dots"><?php for ($i = 0; $i < $dots; ++$i) { echo '<i class="'.($i === ($begin ? 1 : 0) ? 'on' : ($i < ($begin ? 1 : 0) ? 'was' : '')).'"></i>'; } ?></div>
</body></html>
<?php
exit;
__halt_compiler();/*ENGINE*/
