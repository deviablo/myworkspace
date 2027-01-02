<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** The small IMAP server with custom mails in the inbox, UIDs from 1; stops with the object */
final class ImapServer
{
    public readonly int $port;
    /** @var resource */
    private $proc;
    private readonly string $file;

    /** @param list<string> $mails as they are stored on the server */
    public function __construct(array $mails, string ...$can)
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'imap');
        file_put_contents($this->file, json_encode(array_map(base64_encode(...), $mails)));
        $p = proc_open([\PHP_BINARY, __DIR__.'/imap-server.php', 'again', ...$can, $this->file], [1 => ['pipe', 'w']], $pipes);
        $this->proc = \is_resource($p) ? $p : throw new \RuntimeException('Server does not start');
        $this->port = (int) fgets($pipes[1]);
    }

    public function __destruct()
    {
        proc_terminate($this->proc);
        @unlink($this->file);
    }
}
