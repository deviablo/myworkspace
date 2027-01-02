<?php

declare(strict_types=1);

namespace App\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Sending with suitable patience: short when connecting, long after the end of the mail, because the server then checks it and often answers late.
 * If the connection drops at that point, nobody knows whether it was accepted. That is MaybeSent, and it never goes out again by itself.
 */
final class SmtpTransport extends EsmtpTransport
{
    private const CONNECT = 15, TALK = 30, ACCEPT = 120;
    private const END = "\r\n.\r\n";

    /** @param \Closure(): void $handingOver runs immediately before the server can accept the mail */
    public function __construct(string $host, int $port, bool $tls, string $peer, private readonly \Closure $handingOver)
    {
        parent::__construct($host, $port, $tls);
        $stream = $this->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setStreamOptions(['ssl' => ['peer_name' => $peer]]);
            $stream->setTimeout(self::CONNECT);
        }
    }

    public function executeCommand(string $command, array $codes): string
    {
        if (self::END !== $command) {
            $this->patience(preg_match('/^(?:EHLO|HELO|STARTTLS|QUIT|RSET)/', $command) ? self::CONNECT : self::TALK);

            return parent::executeCommand($command, $codes);
        }
        ($this->handingOver)();
        $this->patience(self::ACCEPT);
        try {
            return parent::executeCommand($command, $codes);
        } catch (TransportException $e) {
            throw $e->getCode() > 0 ? $e : new MaybeSent('mail.maybe_sent', 0, $e);
        }
    }

    private function patience(int $seconds): void
    {
        // Symfony sets the timeout only when connecting and does not expose the connection itself
        $socket = \Closure::bind(fn () => $this->stream, $this->getStream(), AbstractStream::class)();
        \is_resource($socket) && stream_set_timeout($socket, $seconds);
    }
}
