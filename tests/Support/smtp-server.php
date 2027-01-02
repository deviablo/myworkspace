<?php

declare(strict_types=1);

/*
 * Small SMTP server for tests: prints its port, accepts one connection and then outputs recipients and content of the mail as JSON.
 * Sends nothing. With an argument it rejects every recipient with it: smtp-server.php "550 unknown"
 * With after=<seconds> it delays its response to the end of the mail by that long, with after=gone it hangs up there.
 */
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";
$c = @stream_socket_accept($server, 60) ?: exit(1);
stream_set_timeout($c, 10);
$say = static fn (string $s) => fwrite($c, $s."\r\n");
$after = str_starts_with($argv[1] ?? '', 'after=') ? substr($argv[1], 6) : null;
$rcpt = [];
$data = '';
$say('220 test');
while (false !== ($line = fgets($c))) {
    $line = rtrim($line);
    if (preg_match('/^RCPT TO:<([^>]+)>/i', $line, $m)) {
        $rcpt[] = $m[1];
        if (isset($argv[1]) && null === $after) {
            $say($argv[1]);
            continue;
        }
    }
    if ('DATA' === strtoupper($line)) {
        $say('354 weiter');
        while (false !== ($line = fgets($c)) && '.' !== rtrim($line)) {
            $data .= $line;
        }
        if ('gone' === $after) {
            break;
        }
        sleep((int) $after);
    }
    if ('QUIT' === strtoupper($line)) {
        $say('221 ende');
        break;
    }
    $say('250 ok');
}
echo json_encode(['rcpt' => $rcpt, 'data' => $data]), "\n";
