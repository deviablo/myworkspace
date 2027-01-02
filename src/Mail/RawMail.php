<?php

declare(strict_types=1);

namespace App\Mail;

use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Message;

/**
 * A mail as it comes from the server. Its content is foreign: any header can be missing, duplicated or garbage.
 * The workspace therefore reads headers itself, which cannot fail. The library only gets what describes the content
 * (Content-…), and only if size and structure fit into memory.
 */
final class RawMail
{
    public const HEAD = 65536;
    public const MAX_HEAD = 1_000_000;
    public const DEPTH = 30;
    public const PARTS = 500;
    /** Parsing needs about this many times the mail's size in memory */
    private const COPIES = 9;

    /** @var array<string, string> lower-case name => first value, because what our own provider added is at the top */
    private array $fields = [];
    /** @var list<string> the provider's check results: the topmost ones, as long as nothing else comes in between */
    private array $checks = [];
    private bool $late = false;
    private int $senders = 0;
    private string $content = '';
    private string $body;
    private int $parts = 0;

    public function __construct(string $raw)
    {
        $raw = self::crlf($raw);
        $p = strpos($raw, "\r\n\r\n");
        $this->body = false === $p ? '' : substr($raw, $p + 4);
        $above = '';
        foreach (self::lines(substr($raw, 0, min(self::MAX_HEAD, false === $p ? \strlen($raw) : $p))) as [$name, $value, $line]) {
            $this->senders += 'from' === $name ? 1 : 0;
            if ('authentication-results' === $name && (!$this->checks || $above === $name)) {
                $this->late = $this->checks ? $this->late : isset($this->fields['received']);
                $this->checks[] = $value;
            }
            $above = $name;
            if (isset($this->fields[$name])) {
                $this->fields[$name] .= \in_array($name, ['to', 'cc', 'bcc'], true) ? ', '.$value : '';
                continue;
            }
            $this->fields[$name] = $value;
            if (str_starts_with($name, 'content-')) {
                $this->content .= $line."\r\n";
            }
        }
    }

    private static function crlf(string $raw): string
    {
        $first = strpos($raw, "\n");
        $loose = false !== $first && (0 === $first || "\r" !== $raw[$first - 1]);
        if (!$loose && (!preg_match('/(?<!\r)\n/', $raw) || preg_match('/^content-transfer-encoding:\s*binary/im', $raw))) {
            return $raw;
        }

        return (string) preg_replace('/(?<!\r)\n/', "\r\n", $raw);
    }

    public static function limit(): int
    {
        return max(100_000, intdiv(self::room(), self::COPIES));
    }

    public static function room(): int
    {
        $max = ini_parse_quantity((string) \ini_get('memory_limit'));

        return ($max > 0 ? $max : 512 * 1024 * 1024) - memory_get_usage();
    }

    /** @return iterable<array{string, string, string}> name, value on one line, line as in the original */
    private static function lines(string $head): iterable
    {
        foreach (preg_split('/\r\n(?![ \t])/', $head) ?: [] as $line) {
            $p = strpos($line, ':');
            if (false !== $p && $p > 0) {
                yield [strtolower(rtrim(substr($line, 0, $p))), trim((string) preg_replace('/\r\n[ \t]+/', ' ', substr($line, $p + 1))), $line];
            }
        }
    }

    public function field(string $name): string { return $this->fields[$name] ?? ''; }

    /** @return array<string, mixed> as in lists (see MailGateway) */
    public function summary(int $uid, bool $seen, string $arrived = ''): array
    {
        $from = Mime::addresses($this->field('from'))[0] ?? ['name' => '', 'addr' => ''];
        $id = static fn (string $s) => mb_substr(trim(Mime::clean($s), '<> '), 0, 500);
        $refs = Mime::ids(Mime::clean($this->field('references')));

        return [
            'uid' => $uid, 'from' => $from['name'] ?: $from['addr'], 'fromAddr' => $from['addr'],
            'to' => Mime::addresses($this->field('to')), 'cc' => Mime::addresses($this->field('cc')),
            'subject' => mb_substr(Mime::clean(Mime::decode($this->field('subject'))), 0, 1000),
            'date' => (Mime::date($this->field('date')) ?? Mime::date($arrived) ?? new \DateTimeImmutable('@0'))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM),
            'seen' => $seen, 'att' => str_contains(strtolower($this->content), 'multipart/mixed'),
            'messageId' => $id($this->field('message-id')), 'inReplyTo' => $id($this->field('in-reply-to')),
            // The first reference is the start of the conversation, after that the most recent ones matter
            'references' => \count($refs) > 50 ? [$refs[0], ...\array_slice($refs, -49)] : $refs,
            'preview' => '', 'real' => false,
        ];
    }

    /**
     * Our own provider checks the sender's domain on receipt and writes the result at the top; anything else counts as unverified.
     * A result below the server's Received header may have been sent along by the sender. Some providers do not check mails
     * from their own customers and leave such lines in place.
     */
    public function isReal(string $imapHost): bool
    {
        $from = Mime::addresses($this->field('from'));
        $of = substr((string) strrchr($from[0]['addr'] ?? '', '@'), 1);
        // Several senders: the provider may have checked a different one than the one shown here
        if ('' === $of || 1 !== $this->senders || 1 !== \count($from)) {
            return false;
        }
        if ($this->late && !Providers::checksBelow($imapHost)) {
            return false;
        }
        foreach ($this->checks as $line) {
            $line = self::plain(strtolower($line));
            $parts = null === $line ? [] : explode(';', $line);
            if (!Providers::vouches($imapHost, $parts)) {
                return false;
            }
            $results = [];
            foreach ($parts as $x) {
                if (preg_match('#^\s*([a-z][a-z0-9-]*)(?:/\d+)?\s*=\s*([a-z]+)#', $x, $m)) {
                    $results[$m[1]][] = [$m[2], $x];
                }
            }
            // Some providers write several lines: continue only if the top one says nothing about the sender
            if (array_diff(array_keys($results), ['bimi', 'arc'])) {
                return self::confirms($results, $of);
            }
        }

        return false;
    }

    /** @param array<string, list<array{string, string}>> $results method => result and its details */
    private static function confirms(array $results, string $of): bool
    {
        $says = static fn (string $x, string $what): string => preg_match('/\sheader\.'.$what.'\s*=\s*([^\s;]+)/', $x, $m) ? $m[1] : '';
        foreach ($results['dmarc'] ?? [] as [$result, $x]) {
            $for = $says($x, 'from');
            if ('pass' !== $result || ('' !== $for && $for !== $of)) {
                return false;
            }
            if ($for === $of) {
                return true;
            }
        }
        foreach ($results['dkim'] ?? [] as [$result, $x]) {
            // header.i is an address, and the sender can write anything before the last "@"
            $signer = $says($x, 'd') ?: substr((string) strrchr($says($x, 'i'), '@'), 1);
            if ('pass' === $result && preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/D', $signer) && ($signer === $of || str_ends_with($of, '.'.$signer))) {
                return true;
            }
        }

        return false;
    }

    /** Without comments and quoted text, because the sender can fill those; null if something does not add up */
    private static function plain(string $s): ?string
    {
        $out = '';
        $deep = 0;
        $quoted = false;
        for ($i = 0, $n = \strlen($s); $i < $n; ++$i) {
            $c = $s[$i];
            if ('\\' === $c && ($quoted || $deep)) {
                ++$i;
            } elseif ($quoted) {
                $quoted = '"' !== $c;
            } elseif ('"' === $c && !$deep) {
                $quoted = true;
                $out .= '"';
            } elseif ('(' === $c) {
                ++$deep;
            } elseif (')' === $c) {
                if (--$deep < 0) {
                    return null;
                }
                $out .= ' ';
            } elseif (!$deep) {
                $out .= $c;
            }
        }

        return $quoted || $deep ? null : $out;
    }

    /**
     * @return array{replyTo: list<array{name: string, addr: string}>, bcc: list<array{name: string, addr: string}>, draft: string}
     */
    public function extra(): array
    {
        return ['replyTo' => Mime::addresses($this->field('reply-to')), 'bcc' => Mime::addresses($this->field('bcc')), 'draft' => $this->field('x-workspace-draft')];
    }

    /**
     * Walks the structure itself and hands the library each part separately: on its own, the library also splits in the middle of text,
     * loses attachments that way and keeps every level in memory once more.
     *
     * @throws TooBig
     *
     * @return array{html: string, text: string, files: list<array{name: string, mime: string, data: string, size: int, cid: string}>}
     */
    public function parse(): array
    {
        $body = $this->body;
        $this->body = '';
        $this->parts = 0;
        $config = Config::make(['options' => ['fallback_date' => '1970-01-01', 'rfc822' => false]]);
        $html = $text = $files = [];
        foreach ($this->leaves($this->content, $body, 0, \strlen($body), 1) as [$head, $from, $to]) {
            $head = (string) preg_replace('/(\bcharset\s*=\s*"?)(?:iso-8859-1|iso8859-1|latin-?1|l1)(?=["\s;]|$)/i', '$1windows-1252', $head);
            $m = Message::fromString($head."MIME-Version: 1.0\r\n\r\n".substr($body, $from, $to - $from), $config);
            if ($m->hasHTMLBody()) {
                $html[] = Mime::utf8($m->getHTMLBody());
            }
            if ($m->hasTextBody()) {
                $text[] = Mime::utf8($m->getTextBody());
            }
            foreach ($m->getAttachments() as $a) {
                $files[] = ['name' => self::fileName($head, (string) $a->name, $data = (string) $a->content), 'mime' => (string) $a->getMimeType(), 'data' => $data, 'size' => \strlen($data), 'cid' => Mime::clean(trim((string) $a->id, '<>'))];
            }
        }

        return ['html' => implode("\n", $html), 'text' => implode("\n", $text), 'files' => $files];
    }

    private static function fileName(string $head, string $name, string $data): string
    {
        if (!preg_match('/name(?:\*\d*)?\*?\s*=/i', $head)) {
            $subject = preg_match('#^content-type:\s*message/rfc822#im', $head) && preg_match('/^subject:((?:.*\R[ \t])*.*)$/im', substr($data, 0, 65536), $m) ? Mime::clean(Mime::decode((string) preg_replace('/\R[ \t]+/', ' ', $m[1]))) : '';
            $name = '' === $subject ? '' : mb_substr($subject, 0, 190).'.eml';
        }

        return str_replace(['/', '\\'], '-', mb_substr(Mime::clean(Mime::decode($name)), 0, 200));
    }

    /**
     * @throws TooBig
     *
     * @return iterable<array{string, int, int}>
     */
    private function leaves(string $head, string $body, int $from, int $to, int $depth): iterable
    {
        if (++$this->parts > self::PARTS || $depth > self::DEPTH) {
            throw new TooBig('mail.big');
        }
        if (!preg_match('#^content-type:\s*multipart/#im', $head)) {
            yield [$head, $from, $to];

            return;
        }
        $any = false;
        foreach ('' === ($b = self::boundary($head)) ? [] : self::split($body, '--'.$b, $from, $to) as [$start, $end]) {
            $any = true;
            // A part starting with a blank line has no header
            $p = "\r\n" === substr($body, $start, 2) ? $start - 2 : strpos($body, "\r\n\r\n", $start);
            $keep = '';
            if (false !== $p && $p < $end && $p - $start <= self::HEAD) {
                foreach (self::lines(substr($body, $start, max(0, $p - $start))) as [$name, , $line]) {
                    if (str_starts_with($name, 'content-') || 'x-attachment-id' === $name) {
                        $keep .= $line."\r\n";
                    }
                }
                $start = min($end, $p + 4);
            }
            yield from $this->leaves($keep, $body, $start, $end, $depth + 1);
        }
        if (!$any) {
            yield ["Content-Type: text/plain\r\n", $from, $to];
        }
    }

    /** A quoted file name can itself contain "boundary=". */
    private static function boundary(string $head): string
    {
        foreach (self::lines($head) as [$name, $value]) {
            if ('content-type' !== $name) {
                continue;
            }
            preg_match_all('/;\s*+([\w*.-]++)\s*+=\s*+(?:"((?:[^"\\\\]++|\\\\.)*+)"|([^\s;"]++))/', $value, $all, PREG_SET_ORDER);
            foreach ($all as $m) {
                if ('boundary' === strtolower($m[1])) {
                    return rtrim(stripslashes($m[3] ?? $m[2]));
                }
            }
        }

        return '';
    }

    /**
     * Only a whole line separates, not the same characters within text or at the start of a longer boundary.
     *
     * @return iterable<array{int, int}>
     */
    private static function split(string $body, string $mark, int $from, int $to): iterable
    {
        $start = null;
        for ($at = $from; false !== ($p = strpos($body, $mark, $at)) && $p < $to; ) {
            $at = $e = $p + \strlen($mark);
            $last = '--' === substr($body, $e, 2);
            $e += $last ? 2 : 0;
            $e += strspn($body, " \t", $e);
            if (($p !== $from && "\r\n" !== substr($body, $p - 2, 2)) || ($e < $to && "\r\n" !== substr($body, $e, 2))) {
                continue;
            }
            if (null !== $start) {
                yield [$start, max($start, $p - 2)];
            }
            if ($last) {
                return;
            }
            // The line ending is left for the next boundary in case the part is empty
            $at = $e;
            $start = min($to, $e + 2);
        }
        if (null !== $start) {
            yield [$start, $to];
        }
    }
}
