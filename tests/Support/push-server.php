<?php

declare(strict_types=1);

/*
 * Small push service for tests: prints its port, accepts notifications and writes each as a line of JSON to the file given
 * as the first argument. The second lists the responses in order, e.g. 503,201; after that the last one applies.
 */
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";
$codes = array_map('intval', explode(',', $argv[2] ?? '201'));
while ($c = @stream_socket_accept($server, 60)) {
    stream_set_timeout($c, 5);
    $head = [];
    fgets($c);
    while (false !== ($line = fgets($c)) && '' !== rtrim($line)) {
        [$k, $v] = explode(':', $line, 2);
        $head[strtolower($k)] = trim($v);
    }
    $body = '';
    $n = (int) ($head['content-length'] ?? 0);
    while (strlen($body) < $n && false !== ($part = fread($c, $n - strlen($body))) && '' !== $part) {
        $body .= $part;
    }
    file_put_contents($argv[1], json_encode(['head' => $head, 'body' => base64_encode($body)])."\n", FILE_APPEND);
    $code = count($codes) > 1 ? array_shift($codes) : $codes[0];
    fwrite($c, "HTTP/1.1 $code X\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($c);
}
