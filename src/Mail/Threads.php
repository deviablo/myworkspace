<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * Groups messages into conversations by references (References, In-Reply-To).
 * Subject and participants only count if a reply has no usable references. Two new mails with the same subject ("Enquiry")
 * stay two conversations, otherwise a reply from the shared mailbox would go to the wrong customer.
 */
final class Threads
{
    private const PREFIX = '/^\s*+(?:(?:re|aw|wg|fwd|fw|antw)\s*+(?:\[\d++\])?\s*+:\s*+)++/i';
    private const SUBJECT = 500;

    public static function normSubject(string $s): string
    {
        return mb_strtolower(trim(mb_substr((string) preg_replace(self::PREFIX, '', mb_substr($s, 0, 4 * self::SUBJECT)), 0, self::SUBJECT)));
    }

    /** @param array<string, mixed> $m */
    public static function key(array $m): string { return self::hash(self::root($m)); }

    /**
     * @param array<string, mixed>       $m
     * @param list<array<string, mixed>> $thread
     */
    public static function belongs(array $m, array $thread, string $key): bool
    {
        $ids = array_filter(array_column($thread, 'messageId'));
        $links = [...($m['references'] ?? []), $m['inReplyTo'] ?? ''];
        if (self::key($m) === $key || array_intersect($links, $ids)) {
            return true;
        }
        foreach ($thread as $t) {
            if ('' !== $m['messageId'] && (\in_array($m['messageId'], $t['references'] ?? [], true) || ($t['inReplyTo'] ?? '') === $m['messageId'])) {
                return true;
            }
        }

        if (!self::looseReply($m)) {
            return false;
        }
        $x = self::people($m);
        $subject = self::normSubject((string) $m['subject']);
        foreach ($thread as $t) {
            if (self::normSubject((string) $t['subject']) === $subject && self::amongThem($x, self::people($t))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $items newest first
     *
     * @return list<array<string, mixed>> the newest message per conversation, with count, unreadCount, uids
     */
    public static function group(array $items): array
    {
        $rootOf = [];
        foreach ($items as $i => $m) {
            $rootOf[$i] = self::root($m);
        }
        $byId = [];
        foreach ($items as $i => $m) {
            if ('' !== ($m['messageId'] ?? '')) {
                $byId['r:'.$m['messageId']] = $i;
            }
        }
        $find = static function (string $r) use (&$rootOf, $byId): string {
            for ($n = 0; $n < 50 && isset($byId[$r]) && $rootOf[$byId[$r]] !== $r; ++$n) {
                $r = $rootOf[$byId[$r]];
            }

            return $r;
        };
        $members = [];
        foreach ($items as $i => $m) {
            $rootOf[$i] = $find($rootOf[$i]);
            $members[$rootOf[$i]][] = $m;
        }
        // Replies without a usable reference. Oldest first, so that everything ends up with the start
        $move = $bySubject = [];
        $old = array_reverse($members);
        // Parse each subject once, then look it up: 200 mails would otherwise mean 40,000 comparisons
        foreach (array_filter($old, static fn (array $l) => self::looseReply($l[\count($l) - 1])) ? $old : [] as $to => $list) {
            foreach ($list as $m) {
                $bySubject[self::normSubject((string) $m['subject'])][] = [$to, self::people($m)];
            }
        }
        foreach ($old as $r => $list) {
            $first = $list[\count($list) - 1];
            if (!self::looseReply($first)) {
                continue;
            }
            $x = self::people($first);
            foreach ($bySubject[self::normSubject((string) $first['subject'])] ?? [] as [$to, $y]) {
                if ($to !== $r && !isset($move[$to]) && self::amongThem($x, $y)) {
                    $move[$r] = $to;
                    break;
                }
            }
        }
        foreach ($rootOf as $i => $r) {
            for ($n = 0; $n < 50 && isset($move[$r]); ++$n) {
                $r = $move[$r];
            }
            $rootOf[$i] = $r;
        }
        $groups = [];
        foreach ($items as $i => $m) {
            $k = self::hash($rootOf[$i]);
            if (!isset($groups[$k])) {
                $groups[$k] = $m + ['thread' => $k, 'count' => 0, 'unreadCount' => 0, 'uids' => [], 'senders' => []];
            }
            ++$groups[$k]['count'];
            $groups[$k]['uids'][] = $m['uid'];
            if (!$m['seen']) {
                ++$groups[$k]['unreadCount'];
            }
            $groups[$k]['att'] = $groups[$k]['att'] || $m['att'];
        }

        return array_values(array_map(static function (array $g) {
            $g['seen'] = 0 === $g['unreadCount'];

            return $g;
        }, $groups));
    }

    private static function hash(string $root): string { return substr(hash('sha256', $root), 0, 32); }

    /** @param array<string, mixed> $m */
    private static function root(array $m): string
    {
        $id = (array_values(array_filter($m['references'] ?? []))[0] ?? '') ?: ($m['inReplyTo'] ?? '') ?: ($m['messageId'] ?? '');

        return '' !== $id ? 'r:'.$id : 's:'.self::normSubject((string) ($m['subject'] ?? ''));
    }

    /** @param array<string, mixed> $m a reply whose start cannot be found through references */
    private static function looseReply(array $m): bool
    {
        return (bool) preg_match(self::PREFIX, trim((string) ($m['subject'] ?? ''))) && \count(array_filter($m['references'] ?? [])) < 2;
    }

    /**
     * @param array<string, mixed> $m
     *
     * @return array{string, array<string, true>} sender and recipients
     */
    private static function people(array $m): array
    {
        $to = array_filter([...array_column($m['to'] ?? [], 'addr'), ...array_column($m['cc'] ?? [], 'addr')], static fn ($a) => \is_string($a) && '' !== $a);

        return [(string) $m['fromAddr'], array_fill_keys(\array_slice($to, 0, 100), true)];
    }

    /**
     * Both write to each other, or the same person to the same people: our replies to two customers do not belong together.
     *
     * @param array{string, array<string, true>} $x
     * @param array{string, array<string, true>} $y
     */
    private static function amongThem(array $x, array $y): bool
    {
        [[$from, $to], [$from2, $to2]] = [$x, $y];

        return (isset($to2[$from]) && isset($to[$from2])) || ($from === $from2 && (!$to || !$to2 || array_intersect_key($to, $to2)));
    }
}
