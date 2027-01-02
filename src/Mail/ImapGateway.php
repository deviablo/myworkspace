<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\EncodingAliases;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;

/**
 * Listing, searching and moving talk to the server directly: the library would fetch every mail separately and reset unread flags on the way.
 * Paths are always the server's own, with umlauts encoded (modified UTF-7).
 */
final class ImapGateway implements MailGateway
{
    /** @var array<int, Client> */
    private array $clients = [];

    public function __construct(private readonly \App\Security\NetGuard $guard) {}

    private function client(MailAccount $a): Client
    {
        $id = (int) $a->getId();
        if (isset($this->clients[$id])) {
            return $this->clients[$id];
        }
        // No connections into the server's internal network
        $server = $this->guard->mailServer($a->getImapHost(), $a->getImapPort(), $a->getImapSecurity(), \App\Security\NetGuard::IMAP);
        $enc = match ($a->getImapSecurity()) { 'ssl' => 'ssl', 'starttls' => 'starttls', default => false };
        $cm = new ClientManager(['options' => ['fetch_order' => 'desc', 'soft_fail' => true, 'rfc822' => true]]);
        $c = $cm->make([
            // Connect to the checked address; the certificate must match the name
            'host' => $server, 'port' => $a->getImapPort(), 'encryption' => $enc, 'validate_cert' => true, 'ssl_options' => ['peer_name' => $a->getImapHost()],
            'username' => $a->getLogin(), 'password' => $a->getPassword(), 'protocol' => 'imap', 'timeout' => 20,
        ]);
        $c->connect();

        return $this->clients[$id] = $c;
    }

    public function test(MailAccount $a): ?Refused
    {
        try {
            $this->protocol($a)->folders('', '*')->validatedData();

            return null;
        } catch (ImapServerErrorException $e) {
            $why = trim((string) preg_replace('/^(?:NO|BAD|BYE)\b/', '', trim(Mime::clean($e->getMessage()))));
            // A server may echo the command, and the password must not show up anywhere
            $why = '' === $a->getPassword() ? $why : str_replace($a->getPassword(), '…', $why);

            return '' === $why ? new Refused('mail.test_login') : new Refused('mail.test_answer', mb_substr($why, 0, 200));
        } catch (AuthFailedException) {
            // Connected, but the sign-in got no answer. That says nothing about the password.
            return new Refused('mail.test_dropped');
        } catch (\Throwable $e) {
            if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'net.')) {
                return new Refused($e->getMessage());
            }
            for ($x = $e; null !== $x; $x = $x->getPrevious()) {
                if (str_contains(mb_strtolower($x->getMessage()), 'certificate')) {
                    return new Refused('mail.test_certificate');
                }
            }

            return new Refused('mail.test_connection');
        }
    }

    private function protocol(MailAccount $a): ImapProtocol
    {
        $p = $this->client($a)->getConnection();

        return $p instanceof ImapProtocol ? $p : throw new \LogicException();
    }

    /** A line break in the folder name would start a new command on the mail server */
    private static function path(string $s): string
    {
        return preg_match('/[\x00-\x1F\x7F]/', $s) ? throw new \RuntimeException('mail.failed') : $s;
    }

    private function open(MailAccount $a, string $folder): ?ImapProtocol
    {
        $c = $this->client($a);
        try {
            $c->openFolder(self::path($folder));
        } catch (\Throwable $e) {
            if (!$c->isConnected()) {
                throw $e;
            }
            $c->setActiveFolder(null);

            return null;
        }

        return $this->protocol($a);
    }

    /**
     * @param list<string|array{string, string}> $what
     *
     * @return list<int> UIDs, newest first
     */
    private static function search(ImapProtocol $p, array $what): array
    {
        $ids = array_map(intval(...), array_filter((array) $p->search($what)->validatedData(), is_numeric(...)));
        rsort($ids);

        return $ids;
    }

    /**
     * Umlauts only work with a charset; if the server rejects that, the longest part without umlauts is searched for.
     *
     * @return list<int>
     */
    private static function searchText(ImapProtocol $p, string $field, string $text): array
    {
        if (!preg_match('/[^\x20-\x7E]/', $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text)))) {
            return self::search($p, [$field, '"'.self::quote($clean).'"']);
        }
        try {
            return self::search($p, ['CHARSET', 'UTF-8', $field, ['{'.\strlen($clean).'}', $clean]]);
        } catch (\Throwable) {
            $parts = preg_split('/[^\x20-\x7E]+/', $clean) ?: [];
            usort($parts, static fn (string $x, string $y) => \strlen(trim($y)) <=> \strlen(trim($x)));

            return '' === trim($parts[0] ?? '') ? [] : self::search($p, [$field, '"'.self::quote($parts[0]).'"']);
        }
    }

    /**
     * Someone else may have moved some of these mails by now.
     *
     * @param list<int> $uids
     *
     * @return list<int>
     */
    private static function present(ImapProtocol $p, array $uids): array
    {
        $uids = array_values(array_filter($uids, static fn (int $u) => $u > 0));

        return $uids ? array_values(array_intersect(self::search($p, ['UID', implode(',', $uids)]), $uids)) : [];
    }

    /**
     * Fetches headers without marking anything as read. Unreadable mails are listed too, otherwise they could never be deleted.
     *
     * @param list<int> $uids
     *
     * @return list<array<string, mixed>> newest first
     */
    private function summaries(MailAccount $a, ImapProtocol $p, array $uids): array
    {
        $out = [];
        $long = 0;
        foreach (array_chunk($uids, 50) as $part) {
            foreach ($p->fetch(['FLAGS', 'INTERNALDATE', 'BODY.PEEK[HEADER]<0.'.RawMail::HEAD.'>'], $part)->validatedData() as $uid => $x) {
                $seen = self::seen($x);
                try {
                    $head = self::literal($x, 'BODY[HEADER]');
                    // Rarely subject or date come after the cut: fetch more of this one mail
                    if (\strlen($head) >= RawMail::HEAD && !str_contains($head, "\r\n\r\n") && $long++ < 10) {
                        $head = self::literal($p->fetch(['FLAGS', 'BODY.PEEK[HEADER]<0.'.RawMail::MAX_HEAD.'>'], [(int) $uid])->validatedData()[$uid] ?? [], 'BODY[HEADER]') ?: $head;
                    }
                    $raw = new RawMail($head."\r\n\r\n");
                    $out[] = ['real' => $raw->isReal($a->getImapHost())] + $raw->summary((int) $uid, $seen, \is_string($x['INTERNALDATE'] ?? null) ? $x['INTERNALDATE'] : '');
                } catch (\Throwable) {
                    $out[] = ['problem' => 'mail.unreadable'] + (new RawMail(''))->summary((int) $uid, $seen);
                }
            }
        }
        usort($out, static fn (array $x, array $y) => [strtotime($y['date']), $y['uid']] <=> [strtotime($x['date']), $x['uid']]);

        return $out;
    }

    private static function seen(mixed $x): bool
    {
        return \is_array($x) && \in_array('\\seen', array_map(strtolower(...), array_filter((array) ($x['FLAGS'] ?? []), is_string(...))), true);
    }

    /** The server names the part with or without the offset ("BODY[HEADER]<0>") */
    private static function literal(mixed $x, string $name): string
    {
        foreach (\is_array($x) ? $x : [] as $k => $v) {
            if (\is_string($v) && str_starts_with(strtoupper((string) $k), $name)) {
                return $v;
            }
        }

        return '';
    }

    public function folders(MailAccount $a): array
    {
        $p = $this->protocol($a);
        $out = [];
        foreach ($p->folders('', '*')->validatedData() as $path => $info) {
            $path = (string) $path;
            $flags = array_map('strtolower', array_filter((array) ($info['flags'] ?? []), is_string(...)));
            if (\in_array('\\noselect', $flags, true) || \in_array('\\nonexistent', $flags, true)) {
                continue;
            }
            $st = [];
            try {
                $st = $p->folderStatus($path)->validatedData();
            } catch (\Throwable) {
            }
            $sep = \is_string($info['delimiter']) && '' !== $info['delimiter'] ? $info['delimiter'] : '/';
            $cut = strrpos($path, $sep);
            $name = (string) EncodingAliases::convert(false === $cut ? $path : substr($path, $cut + \strlen($sep)), 'utf7-imap', 'utf-8');
            $out[] = ['path' => $path, 'name' => $name, 'parent' => false === $cut ? '' : substr($path, 0, $cut), 'sep' => $sep, 'special' => self::special($path, $name, $flags), 'unread' => (int) ($st['unseen'] ?? 0), 'total' => (int) ($st['messages'] ?? 0)];
        }

        return $out;
    }

    /** @param list<string> $flags */
    private static function special(string $path, string $name, array $flags): string
    {
        $n = mb_strtolower($name);
        return match (true) {
            'inbox' === mb_strtolower($path) => 'in',
            \in_array('\\sent', $flags, true) || \in_array($n, ['sent', 'gesendet', 'sent items', 'sent mail', 'gesendete objekte', 'gesendete elemente'], true) => 'se',
            \in_array('\\drafts', $flags, true) || \in_array($n, ['drafts', 'entwürfe', 'entwurf'], true) => 'dr',
            \in_array('\\trash', $flags, true) || \in_array($n, ['trash', 'papierkorb', 'gelöscht', 'deleted', 'deleted items', 'gelöschte elemente', 'gelöschte objekte'], true) => 'tr',
            \in_array('\\junk', $flags, true) || \in_array($n, ['junk', 'spam', 'junk-e-mail', 'unerwünscht'], true) => 'sp',
            \in_array('\\archive', $flags, true) || \in_array($n, ['archive', 'archiv'], true) => 'ar',
            default => '',
        };
    }

    public function child(MailAccount $a, string $parent, string $name): string
    {
        $all = $this->folders($a);
        $sep = $all[0]['sep'] ?? '/';
        // Some servers only allow folders below the inbox
        if ('' === $parent && array_filter($all, static fn (array $f) => str_starts_with($f['path'], 'INBOX'.$sep)) && !array_filter($all, static fn (array $f) => '' === $f['parent'] && 'INBOX' !== strtoupper($f['path']))) {
            $parent = 'INBOX';
        }

        return ('' === $parent ? '' : $parent.$sep).EncodingAliases::convert(trim(str_replace([$sep, '*', '%'], ' ', $name)), 'utf-8', 'utf7-imap');
    }

    public function list(MailAccount $a, string $folder, int $page, int $perPage, string $filter, string $query): array
    {
        $p = $this->open($a, $folder);
        if (null === $p) {
            return ['items' => [], 'total' => 0];
        }
        $ids = '' !== $query ? self::searchText($p, 'TEXT', $query) : self::search($p, ['unread' === $filter ? 'UNSEEN' : 'ALL']);
        $items = $this->summaries($a, $p, \array_slice($ids, ($page - 1) * $perPage, $perPage));
        if ('att' === $filter) {
            $items = array_values(array_filter($items, static fn ($i) => $i['att']));
        }

        return ['items' => $items, 'total' => \count($ids)];
    }

    /**
     * Text for a search command. Subject and Message-ID come from foreign mails: a line break or quotation mark in them
     * would otherwise turn the search into a separate command to the mail server.
     */
    public static function quote(string $s): string
    {
        return addcslashes(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s)), '"\\');
    }

    /**
     * Asks for the size first: once memory runs out, nothing can be caught any more.
     *
     * @return array{RawMail, array{html: string, text: string, files: list<array{name: string, mime: string, data: string, size: int, cid: string}>}, string}|string|null the reason if it cannot be opened
     */
    private function full(MailAccount $a, string $folder, int $uid, int $max = \PHP_INT_MAX): array|string|null
    {
        $p = $this->open($a, $folder);
        if (null === $p || !self::present($p, [$uid])) {
            return null;
        }
        if ((int) ($p->sizes([$uid])->validatedData()[$uid] ?? 0) > min($max, RawMail::limit())) {
            return 'mail.big';
        }
        try {
            $x = $p->fetch(['INTERNALDATE', 'BODY.PEEK[]'], [$uid])->validatedData()[$uid] ?? [];
            $raw = new RawMail(self::literal($x, 'BODY[]'));
            $date = \is_array($x) && \is_string($x['INTERNALDATE'] ?? null) ? $x['INTERNALDATE'] : '';
            unset($x);

            return [$raw, $raw->parse(), $date];
        } catch (TooBig) {
            return 'mail.big';
        } catch (\Throwable) {
            return 'mail.unreadable';
        }
    }

    public function message(MailAccount $a, string $folder, int $uid, bool $markSeen, int $max = \PHP_INT_MAX, bool $data = false): ?array
    {
        $m = $this->full($a, $folder, $uid, $max);
        if (null === $m) {
            return null;
        }
        if ($markSeen) {
            $this->setSeen($a, $folder, [$uid], true);
        }
        if (\is_string($m)) {
            $p = $this->open($a, $folder);
            $s = null === $p ? [] : $this->summaries($a, $p, [$uid]);

            return $s ? ['problem' => $m, 'seen' => true, 'replyTo' => [], 'bcc' => [], 'draft' => '', 'html' => '', 'text' => '', 'attachments' => []] + $s[0] : null;
        }
        [$raw, $c, $date] = $m;
        $atts = [];
        foreach ($c['files'] as $i => $f) {
            $atts[] = ['index' => $i, 'name' => $f['name'], 'size' => $f['size'], 'mime' => $f['mime'], 'inline' => Mime::embedded($f['cid'], $c['html']), 'cid' => $f['cid']] + ($data ? ['data' => $f['data']] : []);
        }

        return ['real' => $raw->isReal($a->getImapHost())] + $raw->summary($uid, true, $date) + $raw->extra() + ['html' => $c['html'], 'text' => $c['text'], 'attachments' => $atts];
    }

    public function attachment(MailAccount $a, string $folder, int $uid, int $index): ?array
    {
        $m = $this->full($a, $folder, $uid);
        $f = \is_array($m) ? $m[1]['files'][$index] ?? null : null;

        return null === $f ? null : ['name' => $f['name'], 'mime' => $f['mime'], 'data' => $f['data']];
    }

    public function exist(MailAccount $a, string $folder, array $uids): array
    {
        $p = $this->open($a, $folder);

        return null === $p ? [] : self::present($p, $uids);
    }

    public function setSeen(MailAccount $a, string $folder, array $uids, bool $seen): void
    {
        $p = $this->open($a, $folder);
        foreach (null === $p ? [] : self::present($p, $uids) as $uid) {
            $p?->store(['\\Seen'], $uid, null, $seen ? '+' : '-')->validate();
        }
    }

    public function move(MailAccount $a, string $folder, array $uids, string $target): array
    {
        $p = $this->open($a, $folder);
        $uids = null === $p ? [] : self::present($p, $uids);
        if (null === $p || !$uids) {
            return [];
        }
        $ids = array_filter(array_column($this->summaries($a, $p, $uids), 'messageId'));
        // Anything in the target from this UID on is new. If the target folder is missing, it fails here, before anything changes.
        $next = (int) ($p->folderStatus(self::path($target))->validatedData()['uidnext'] ?? 0);
        if (\in_array('MOVE', array_map(strtoupper(...), array_filter((array) $p->getCapabilities()->validatedData(), is_string(...))), true)) {
            $p->moveManyMessages($uids, $target)->validate();
        } else {
            $p->copyManyMessages($uids, $target)->validate();
            $this->drop($p, $uids);
        }
        $t = $next > 0 ? $this->open($a, $target) : null;
        if (null === $t) {
            return [];
        }
        // "n:*" always returns at least the last mail, even if it is older
        $new = array_values(array_filter(self::search($t, ['UID', $next.':*']), static fn (int $u) => $u >= $next));

        // If something else arrived at the same moment, the Message-ID decides
        return \count($new) === \count($uids) ? $new : array_column(array_filter($this->summaries($a, $t, $new), static fn (array $m) => \in_array($m['messageId'], $ids, true)), 'uid');
    }

    /** @param list<int> $uids */
    private function drop(ImapProtocol $p, array $uids): void
    {
        foreach ($uids as $uid) {
            $p->store(['\\Deleted'], $uid, null, '+')->validate();
        }
        $p->expunge()->validate();
    }

    public function delete(MailAccount $a, string $folder, array $uids): void
    {
        $p = $this->open($a, $folder);
        $uids = null === $p ? [] : self::present($p, $uids);
        if (null !== $p && $uids) {
            $this->drop($p, $uids);
        }
    }

    public function append(MailAccount $a, string $folder, string $raw, bool $seen): void
    {
        $this->protocol($a)->appendMessage(self::path($folder), $raw, $seen ? ['\\Seen'] : null)->validate();
    }

    public function createFolder(MailAccount $a, string $path): void
    {
        $p = $this->protocol($a);
        $p->createFolder(self::path($path))->validate();
        try {
            $p->subscribeFolder($path);
        } catch (\Throwable) {
        }
    }

    public function renameFolder(MailAccount $a, string $path, string $newPath): void
    {
        $this->client($a)->openFolder('INBOX');
        $this->protocol($a)->renameFolder(self::path($path), self::path($newPath))->validate();
    }

    public function deleteFolder(MailAccount $a, string $path): void
    {
        $this->client($a)->openFolder('INBOX');
        $this->protocol($a)->deleteFolder(self::path($path))->validate();
    }

    public function findBySubject(MailAccount $a, string $folder, string $subject): array
    {
        $p = '' === trim($subject) ? null : $this->open($a, $folder);

        return null === $p ? [] : $this->summaries($a, $p, \array_slice(self::searchText($p, 'SUBJECT', $subject), 0, 30));
    }

    public function findById(MailAccount $a, string $folder, string $id): ?array
    {
        $p = '' === $id ? null : $this->open($a, $folder);
        foreach (null === $p ? [] : $this->summaries($a, $p, \array_slice(self::search($p, ['HEADER', 'Message-ID', '"<'.self::quote($id).'>"']), 0, 5)) as $m) {
            if ($m['messageId'] === $id) {
                return $m;
            }
        }

        return null;
    }

    public function unreadInbox(MailAccount $a): int
    {
        return (int) ($this->protocol($a)->folderStatus('INBOX')->validatedData()['unseen'] ?? 0);
    }

    public function inboxSince(MailAccount $a, ?int $uid): array
    {
        if (null === $uid) {
            return ['items' => [], 'max' => max(0, (int) ($this->protocol($a)->folderStatus('INBOX')->validatedData()['uidnext'] ?? 1) - 1)];
        }
        $p = $this->open($a, 'INBOX');
        $new = null === $p ? [] : array_values(array_filter(self::search($p, ['UID', ($uid + 1).':*']), static fn (int $u) => $u > $uid));

        // Mailbox was moved: UIDs start over, otherwise nothing new would ever arrive again
        if (!$new && ($last = max(0, (int) ($this->protocol($a)->folderStatus('INBOX')->validatedData()['uidnext'] ?? $uid + 1) - 1)) < $uid) {
            return ['items' => [], 'max' => $last];
        }

        $new = \array_slice($new, -500);

        return ['items' => null === $p ? [] : $this->summaries($a, $p, $new), 'max' => max([$uid, ...$new])];
    }
}
