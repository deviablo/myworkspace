<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** For development and tests only: a sample mailbox in var/demo-mail/<environment>/<account>.json. */
final class DemoGateway implements MailGateway
{
    public function __construct(#[Autowire('%kernel.project_dir%/var/demo-mail/%kernel.environment%%env(default::TEST_TOKEN)%')] private readonly string $dir) {}

    /** @return array{folders: array<string, array{name: string, special: string, messages: list<array<string, mixed>>}>, next: int} */
    private function load(MailAccount $a): array
    {
        $f = $this->file($a);
        if (!is_file($f)) {
            $d = ['next' => 1, 'folders' => []];
            foreach ([['INBOX', 'in'], ['Drafts', 'dr'], ['Sent', 'se'], ['Archive', 'ar'], ['Junk', 'sp'], ['Trash', 'tr']] as [$p, $s]) {
                $d['folders'][$p] = ['name' => $p, 'special' => $s, 'messages' => []];
            }

            return $d;
        }

        return json_decode((string) file_get_contents($f), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $d */
    private function save(MailAccount $a, array $d): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        file_put_contents($this->file($a), json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function file(MailAccount $a): string { return $this->dir.'/'.$a->getId().'.json'; }

    /**
     * @param array<string, mixed> $m
     */
    public function put(MailAccount $a, string $folder, array $m): void
    {
        $d = $this->load($a);
        $m['uid'] = $d['next']++;
        $d['folders'][$folder]['messages'][] = $m;
        $this->save($a, $d);
    }

    public function reset(MailAccount $a): void { @unlink($this->file($a)); }

    public function test(MailAccount $a): ?Refused { return null; }

    public function folders(MailAccount $a): array
    {
        $out = [];
        foreach ($this->load($a)['folders'] as $path => $f) {
            $out[] = ['path' => (string) $path, 'name' => $f['name'], 'parent' => str_contains((string) $path, '/') ? substr((string) $path, 0, (int) strrpos((string) $path, '/')) : '', 'sep' => '/', 'special' => $f['special'],
                'unread' => \count(array_filter($f['messages'], static fn ($m) => !$m['seen'])), 'total' => \count($f['messages'])];
        }

        return $out;
    }

    public function list(MailAccount $a, string $folder, int $page, int $perPage, string $filter, string $query): array
    {
        $msgs = $this->load($a)['folders'][$folder]['messages'] ?? [];
        usort($msgs, static fn ($x, $y) => strcmp($y['date'], $x['date']));
        $q = mb_strtolower($query);
        $msgs = array_values(array_filter($msgs, static fn ($m) => ('unread' !== $filter || !$m['seen']) && ('att' !== $filter || [] !== $m['attachments'])
            && ('' === $q || str_contains(mb_strtolower($m['from'].' '.$m['fromAddr'].' '.implode(' ', array_column([...$m['to'], ...($m['cc'] ?? [])], 'addr')).' '.$m['subject'].' '.$m['text']), $q))));
        $items = array_map(static fn ($m) => self::summary($m), \array_slice($msgs, ($page - 1) * $perPage, $perPage));

        return ['items' => $items, 'total' => \count($msgs)];
    }

    /**
     * @param array<string, mixed> $m
     *
     * @return array<string, mixed>
     */
    private static function summary(array $m): array
    {
        return [
            'uid' => $m['uid'], 'from' => $m['from'], 'fromAddr' => $m['fromAddr'], 'to' => $m['to'], 'cc' => $m['cc'] ?? [], 'subject' => $m['subject'], 'date' => $m['date'],
            'seen' => $m['seen'], 'att' => [] !== $m['attachments'], 'messageId' => $m['messageId'], 'inReplyTo' => $m['inReplyTo'] ?? '', 'references' => $m['references'] ?? [],
            'real' => $m['real'] ?? true,
            'preview' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $m['text'])), 0, 120),
        ];
    }

    public function message(MailAccount $a, string $folder, int $uid, bool $markSeen, int $max = \PHP_INT_MAX, bool $data = false): ?array
    {
        $d = $this->load($a);
        foreach ($d['folders'][$folder]['messages'] ?? [] as $i => $m) {
            if ($m['uid'] === $uid) {
                if ($markSeen && !$m['seen']) {
                    $d['folders'][$folder]['messages'][$i]['seen'] = true;
                    $this->save($a, $d);
                }

                return self::summary($m) + ['replyTo' => $m['replyTo'] ?? [], 'bcc' => $m['bcc'] ?? [], 'draft' => $m['draft'] ?? '', 'seen' => true, 'html' => $m['html'], 'text' => $m['text'],
                    'attachments' => array_map(static fn ($x, $k) => ['index' => $k, 'name' => $x['name'], 'size' => \strlen(base64_decode($x['data'])), 'mime' => $x['mime'], 'inline' => Mime::embedded($x['cid'] ?? '', $m['html']), 'cid' => $x['cid'] ?? ''] + ($data ? ['data' => (string) base64_decode($x['data'])] : []), $m['attachments'], array_keys($m['attachments']))];
            }
        }

        return null;
    }

    public function attachment(MailAccount $a, string $folder, int $uid, int $index): ?array
    {
        foreach ($this->load($a)['folders'][$folder]['messages'] ?? [] as $m) {
            if ($m['uid'] === $uid && isset($m['attachments'][$index])) {
                $x = $m['attachments'][$index];

                return ['name' => $x['name'], 'mime' => $x['mime'], 'data' => (string) base64_decode($x['data'])];
            }
        }

        return null;
    }

    public function setSeen(MailAccount $a, string $folder, array $uids, bool $seen): void
    {
        $d = $this->load($a);
        foreach ($d['folders'][$folder]['messages'] ?? [] as $i => $m) {
            if (\in_array($m['uid'], $uids, true)) {
                $d['folders'][$folder]['messages'][$i]['seen'] = $seen;
            }
        }
        $this->save($a, $d);
    }

    public function move(MailAccount $a, string $folder, array $uids, string $target): array
    {
        $d = $this->load($a);
        $keep = [];
        $new = [];
        foreach ($d['folders'][$folder]['messages'] ?? [] as $m) {
            if (\in_array($m['uid'], $uids, true) && isset($d['folders'][$target])) {
                $m['uid'] = $d['next']++;
                $new[] = $m['uid'];
                $d['folders'][$target]['messages'][] = $m;
            } else {
                $keep[] = $m;
            }
        }
        $d['folders'][$folder]['messages'] = $keep;
        $this->save($a, $d);

        return $new;
    }

    public function delete(MailAccount $a, string $folder, array $uids): void
    {
        $d = $this->load($a);
        $d['folders'][$folder]['messages'] = array_values(array_filter($d['folders'][$folder]['messages'] ?? [], static fn ($m) => !\in_array($m['uid'], $uids, true)));
        $this->save($a, $d);
    }

    public function append(MailAccount $a, string $folder, string $raw, bool $seen): void
    {
        $m = new RawMail($raw);
        $c = $m->parse();
        $this->put($a, $folder, ['date' => \App\Tasks\Clock::now()->format(DATE_ATOM), 'html' => $c['html'], 'text' => trim($c['text']),
            'attachments' => array_map(static fn (array $f) => ['name' => $f['name'], 'mime' => $f['mime'], 'data' => base64_encode($f['data']), 'cid' => $f['cid']], $c['files'])] + $m->summary(0, $seen) + $m->extra());
    }

    public function exist(MailAccount $a, string $folder, array $uids): array { return array_values(array_intersect($uids, array_column($this->load($a)['folders'][$folder]['messages'] ?? [], 'uid'))); }

    public function child(MailAccount $a, string $parent, string $name): string { return ('' === $parent ? '' : $parent.'/').trim(str_replace('/', ' ', $name)); }

    public function createFolder(MailAccount $a, string $path): void
    {
        $d = $this->load($a);
        $d['folders'][$path] ??= ['name' => basename($path), 'special' => '', 'messages' => []];
        $this->save($a, $d);
    }

    public function renameFolder(MailAccount $a, string $path, string $newPath): void
    {
        $d = $this->load($a);
        $new = [];
        foreach ($d['folders'] as $p => $f) {
            if ($p === $path || str_starts_with((string) $p, $path.'/')) {
                $np = $newPath.substr((string) $p, \strlen($path));
                $f['name'] = basename($np);
                $new[$np] = $f;
            } else {
                $new[$p] = $f;
            }
        }
        $d['folders'] = $new;
        $this->save($a, $d);
    }

    public function deleteFolder(MailAccount $a, string $path): void
    {
        $d = $this->load($a);
        foreach (array_keys($d['folders']) as $p) {
            if ($p === $path || str_starts_with((string) $p, $path.'/')) {
                unset($d['folders'][$p]);
            }
        }
        $this->save($a, $d);
    }

    public function findBySubject(MailAccount $a, string $folder, string $subject): array
    {
        $n = Threads::normSubject($subject);

        return array_values(array_map(static fn ($m) => self::summary($m), array_filter($this->load($a)['folders'][$folder]['messages'] ?? [], static fn ($m) => Threads::normSubject($m['subject']) === $n)));
    }

    public function findById(MailAccount $a, string $folder, string $id): ?array
    {
        foreach ($this->load($a)['folders'][$folder]['messages'] ?? [] as $m) {
            if ($m['messageId'] === $id) {
                return self::summary($m);
            }
        }

        return null;
    }

    public function unreadInbox(MailAccount $a): int
    {
        return \count(array_filter($this->load($a)['folders']['INBOX']['messages'] ?? [], static fn ($m) => !$m['seen']));
    }

    public function inboxSince(MailAccount $a, ?int $uid): array
    {
        $msgs = $this->load($a)['folders']['INBOX']['messages'] ?? [];
        $max = array_reduce($msgs, static fn ($c, $m) => max($c, (int) $m['uid']), 0);
        if (null === $uid) {
            return ['items' => [], 'max' => $max];
        }

        return ['items' => array_values(array_map(static fn ($m) => self::summary($m), array_filter($msgs, static fn ($m) => (int) $m['uid'] > $uid))), 'max' => max($max, $uid)];
    }
}
