<?php

declare(strict_types=1);

/*
 * Small in-memory IMAP server for tests: prints its port, serves one connection and then outputs the commands as JSON.
 * It is deliberately as quirky as real servers: answers in mailbox order, encodes umlauts in folder names and supports
 * MOVE and umlauts in searches only on request. Usage: imap-server.php [move] [utf8] [again] [file]
 * login=response: rejects the sign-in with it; login= hangs up without a response.
 * again: several connections in a row. file: JSON list of base64-encoded mails that replace the built-in ones in the inbox.
 */
$can = array_slice($argv, 1);
$mail = static fn (string $subject, string $id, string $date, string $body = 'Hallo', string $x = '') => "From: Kunde <kunde@x.example>\r\nTo: info@firma.example\r\nSubject: ".mb_encode_mimeheader($subject, 'UTF-8', 'Q')."\r\nDate: $date\r\nMessage-ID: <$id>\r\n{$x}Content-Type: text/plain; charset=UTF-8\r\n\r\n$body\r\n";
$box = [
    'INBOX' => [
        1 => ['f' => ['\Seen'], 'r' => $mail('Anfrage', 'a1@x', 'Mon, 11 Jan 2027 09:00:00 +0100')],
        2 => ['f' => [], 'r' => $mail('Rückfrage', 'b1@x', 'Tue, 12 Jan 2027 09:00:00 +0100', 'Größe?')],
        3 => ['f' => [], 'r' => $mail('Re: Anfrage', 'a2@x', 'Wed, 13 Jan 2027 09:00:00 +0100', 'Noch da?', "In-Reply-To: <a1@x>\r\nReferences: <a1@x>\r\n")],
        4 => ['f' => [], 'r' => $mail('Böse', 'c NOT KEYWORD x', 'Wed, 13 Jan 2027 08:00:00 +0100')],
    ],
    'Entw&APw-rfe' => [], 'Sent' => [], 'Gel&APY-schte Elemente' => [], 'Archive' => [1 => ['f' => ['\Seen'], 'r' => $mail('Alt', 'z@x', 'Fri, 1 Jan 2027 09:00:00 +0100')]], 'Auftr&AOQ-ge' => [],
];
if (is_file($file = (string) end($can))) {
    $box['INBOX'] = [];
    foreach (json_decode((string) file_get_contents($file), true) as $i => $raw) {
        $box['INBOX'][$i + 1] = ['f' => [], 'r' => (string) base64_decode($raw)];
    }
}
$next = array_map(static fn (array $l) => $l ? max(array_keys($l)) + 1 : 1, $box);
$server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['socket' => ['tcp_nodelay' => true]])) ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";
$log = [];
$literal = '';
do {
$c = @stream_socket_accept($server, 60) ?: exit(0);
stream_set_timeout($c, in_array('again', $can, true) ? 1 : 10);
$say = static fn (string $s) => fwrite($c, $s."\r\n");
$open = '';
$say('* OK bereit');
while (false !== ($line = fgets($c))) {
    $line = rtrim($line, "\r\n");
    while (preg_match('/\{(\d+)\}$/', $line, $m)) {
        $say('+ weiter');
        $data = '';
        while (strlen($data) < (int) $m[1] && false !== ($part = fread($c, (int) $m[1] - strlen($data)))) {
            $data .= $part;
        }
        $literal = $data;
        // A whole mail is too large for the patterns below
        $data = strlen($data) > 10000 ? '' : $data;
        $line = substr($line, 0, -strlen($m[0])).'"'.addcslashes($data, '"\\').'"'.rtrim((string) fgets($c), "\r\n");
    }
    [$tag, $cmd] = explode(' ', $line, 2) + [1 => ''];
    $log[] = $cmd;
    preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/s', $cmd, $q);
    $arg = array_map(stripslashes(...), $q[1]);
    $uids = static function (string $set) use (&$box, &$open): array {
        $all = array_keys($box[$open]);
        $out = [];
        foreach (explode(',', $set) as $p) {
            [$a, $b] = explode(':', $p) + [1 => $p];
            $top = $all ? max($all) : 0;
            [$a, $b] = [min((int) $a, '*' === $b ? $top : (int) $b), max((int) $a, '*' === $b ? $top : (int) $b)];
            $out = [...$out, ...array_filter($all, static fn (int $u) => $u >= $a && $u <= $b)];
        }
        sort($out);

        return array_values(array_unique($out));
    };
    foreach (str_starts_with($cmd, 'LOGIN ') ? $can : [] as $x) {
        if (str_starts_with($x, 'login=')) {
            'login=' === $x || $say($tag.' '.substr($x, 6));
            break 2;
        }
    }
    $no = static fn (string $s) => $say("$tag NO $s");
    if (preg_match('/^(LOGIN|NOOP|SUBSCRIBE|ID)/i', $cmd)) {
    } elseif (str_starts_with($cmd, 'CAPABILITY')) {
        $say('* CAPABILITY IMAP4rev1'.(in_array('move', $can, true) ? ' MOVE' : ''));
    } elseif (str_starts_with($cmd, 'LIST')) {
        foreach ($box as $path => $_) {
            $say('* LIST (\HasNoChildren) "/" "'.$path.'"');
        }
    } elseif (str_starts_with($cmd, 'STATUS')) {
        if (!isset($box[$arg[0]])) {
            $no('no such folder');
            continue;
        }
        $say('* STATUS "'.$arg[0].'" (MESSAGES '.count($box[$arg[0]]).' UNSEEN '.count(array_filter($box[$arg[0]], static fn (array $m) => !in_array('\Seen', $m['f'], true))).' RECENT 0 UIDNEXT '.$next[$arg[0]].' UIDVALIDITY 1)');
    } elseif (preg_match('/^(SELECT|EXAMINE)/', $cmd)) {
        if (!isset($box[$arg[0]])) {
            $no('no such folder');
            continue;
        }
        $open = $arg[0];
        $say('* FLAGS (\Seen \Deleted)');
        $say('* '.count($box[$open]).' EXISTS');
        $say('* OK [UIDNEXT '.$next[$open].'] weiter');
    } elseif (preg_match('/^UID SEARCH (.*)$/s', $cmd, $m)) {
        if (str_starts_with($m[1], 'CHARSET') && !in_array('utf8', $can, true)) {
            $no('[BADCHARSET (US-ASCII)] unbekannt');
            continue;
        }
        if (preg_match('/[^\x20-\x7E]/', $m[1]) && !str_starts_with($m[1], 'CHARSET')) {
            $say("$tag BAD Umlaut ohne Zeichensatz");
            continue;
        }
        $hit = match (true) {
            1 === preg_match('/^UID (\S+)$/', $m[1], $u) => $uids($u[1]),
            'ALL' === $m[1] => array_keys($box[$open]),
            'UNSEEN' === $m[1] => array_keys(array_filter($box[$open], static fn (array $x) => !in_array('\Seen', $x['f'], true))),
            1 === preg_match('/^HEADER Message-ID "/', $m[1]) => array_keys(array_filter($box[$open], static fn (array $x) => 1 === preg_match('/^Message-ID: (.*)$/mi', $x['r'], $h) && str_contains($h[1], $arg[0]))),
            1 === preg_match('/(SUBJECT|TEXT) "/', $m[1], $u) => array_keys(array_filter($box[$open], static fn (array $x) => str_contains(mb_strtolower('SUBJECT' === $u[1] ? (string) @iconv_mime_decode((string) preg_replace('/^.*?\nSubject: (.*?)\r\n.*$/s', '$1', $x['r'])) : (string) preg_replace_callback('/=\?.*?\?=/', static fn (array $w) => (string) @iconv_mime_decode($w[0]), $x['r'])), mb_strtolower($arg[0])))),
            default => null,
        };
        if (null === $hit) {
            $say("$tag BAD unbekannte Suche");
            continue;
        }
        $say('* SEARCH'.($hit ? ' '.implode(' ', $hit) : ''));
    } elseif (preg_match('/^UID FETCH (\S+) \(?(.+?)\)?$/', $cmd, $m)) {
        foreach ($uids($m[1]) as $u) {
            $raw = $box[$open][$u]['r'];
            $out = [];
            foreach (explode(' ', $m[2]) as $what) {
                $lit = static fn (string $name, string $data) => $name.' {'.strlen($data)."}\r\n".$data;
                $out[] = match (true) {
                    'FLAGS' === $what => 'FLAGS ('.implode(' ', $box[$open][$u]['f']).')',
                    'INTERNALDATE' === $what => 'INTERNALDATE "10-Jan-2027 08:00:00 +0100"',
                    'RFC822.SIZE' === $what => 'RFC822.SIZE '.($box[$open][$u]['size'] ?? strlen($raw)),
                    'BODY.PEEK[]' === $what => $lit('BODY[]', $raw),
                    1 === preg_match('/^BODY\.PEEK\[HEADER\]<0\.(\d+)>$/', $what, $h) => $lit('BODY[HEADER]<0>', substr((string) strstr($raw."\r\n\r\n", "\r\n\r\n", true)."\r\n\r\n", 0, (int) $h[1])),
                    default => exit("unbekannt: $what"),
                };
            }
            fwrite($c, '* '.(array_search($u, array_keys($box[$open]), true) + 1)." FETCH (UID $u ".implode(' ', $out).")\r\n");
        }
    } elseif (preg_match('/^UID STORE (\S+) ([+-])FLAGS(?:\.SILENT)? \((.*)\)/', $cmd, $m)) {
        foreach ($uids($m[1]) as $u) {
            $f = array_diff($box[$open][$u]['f'], [$m[3]]);
            $box[$open][$u]['f'] = array_values('+' === $m[2] ? [...$f, $m[3]] : $f);
        }
    } elseif (preg_match('/^UID (COPY|MOVE) (\S+)/', $cmd, $m)) {
        if ('MOVE' === $m[1] && !in_array('move', $can, true)) {
            $say("$tag BAD no MOVE");
            continue;
        }
        foreach ($uids($m[2]) as $u) {
            $box[$arg[0]][$next[$arg[0]]++] = $box[$open][$u];
            if ('MOVE' === $m[1]) {
                unset($box[$open][$u]);
            }
        }
    } elseif (str_starts_with($cmd, 'EXPUNGE')) {
        $box[$open] = array_filter($box[$open], static fn (array $x) => !in_array('\Deleted', $x['f'], true));
    } elseif (str_starts_with($cmd, 'APPEND')) {
        $box[$arg[0]][$next[$arg[0]]++] = ['f' => str_contains($cmd, '(\Seen)') ? ['\Seen'] : [], 'r' => $literal];
    } elseif (str_starts_with($cmd, 'CREATE')) {
        $box[$arg[0]] = [];
        $next[$arg[0]] = 1;
    } elseif (str_starts_with($cmd, 'RENAME')) {
        [$box[$arg[1]], $next[$arg[1]]] = [$box[$arg[0]], $next[$arg[0]]];
        unset($box[$arg[0]]);
    } elseif (str_starts_with($cmd, 'DELETE')) {
        unset($box[$arg[0]]);
    } elseif (str_starts_with($cmd, 'LOGOUT')) {
        $say('* BYE');
        $say("$tag OK");
        break;
    } else {
        $say("$tag BAD unbekannt");
        continue;
    }
    $say("$tag OK fertig");
}
} while (in_array('again', $can, true));
echo json_encode($log), "\n";
