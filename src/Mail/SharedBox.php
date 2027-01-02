<?php

declare(strict_types=1);

namespace App\Mail;

use App\Calendar\PresenceHistory;
use App\Entity\MailAccount;
use App\Entity\MailThreadState;
use App\Entity\Member;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Everyone with access may do everything. The others only wait while someone is writing a reply.
 *
 * @phpstan-type Move array{folder: string|null, from: string|null, uids: list<int>}
 */
final class SharedBox
{
    /** How many inbox mails are looked at in one go: grouping needs all of them, not just one page */
    public const INBOX = 200;

    /** @var array<string, true>|null who is absent today */
    private ?array $away = null;

    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly PresenceHistory $presence) {}

    public function state(MailAccount $a, string $key): MailThreadState
    {
        $repo = $this->em->getRepository(MailThreadState::class);
        $s = $repo->findOneBy(['account' => $a, 'threadKey' => $key]);
        if (null === $s) {
            // Two people can touch the same conversation for the first time at the same moment
            $this->em->getConnection()->executeStatement('INSERT IGNORE INTO mail_threads (account_id, thread_key, status, since, taken_seen) VALUES (?, ?, ?, ?, 0)', [$a->getId(), $key, MailThreadState::OPEN, Clock::now()->format('Y-m-d H:i:s')]);
            $s = $repo->findOneBy(['account' => $a, 'threadKey' => $key]) ?? throw new \LogicException();
        }

        return $s;
    }

    /**
     * @param list<int> $uids
     *
     * @return array{thread: string, moved: Move, prev: array<string, mixed>}
     */
    public function act(MailAccount $a, string $key, string $do, Member $me, string $folder, array $uids): array
    {
        $s = $this->state($a, $key);
        $writer = $s->writer();
        if (null !== $writer && $writer !== $me) {
            throw new Busy($writer->getFirstName());
        }
        $prev = ['status' => $s->getStatus(), 'by' => $s->getPerson()?->getId(), 'doneBy' => $s->getDoneBy()?->getId(), 'since' => $s->getSince()->format(DATE_ATOM)];
        $moved = ['folder' => null, 'from' => null, 'uids' => []];
        switch ($do) {
            case 'take':
                $s->work($me);
                break;
            case 'free':
                $s->open();
                break;
            case 'done':
                // Move first, then record: if moving fails, everything stays as it was
                $moved = $this->move($a, $key, $folder, $uids, $this->mail->archive($a));
                $s->done($me);
                break;
            case 'reopen':
                $moved = $this->move($a, $key, $folder, $uids, 'INBOX');
                $s->open();
                break;
            default:
                throw new \InvalidArgumentException('mail.failed');
        }

        return ['thread' => $key, 'moved' => $moved, 'prev' => $prev];
    }

    /** @param array<string, mixed> $u what act() returned */
    public function undo(MailAccount $a, string $key, Member $me, array $u): void
    {
        $this->mayWrite($a, $key, $me);
        $m = $u['moved'] ?? [];
        if (\is_array($m) && \is_string($m['folder'] ?? null) && \is_string($m['from'] ?? null) && !empty($m['uids'])) {
            $this->mail->gateway($a)->move($a, $m['folder'], array_map(intval(...), (array) $m['uids']), $m['from']);
        }
        $p = \is_array($u['prev'] ?? null) ? $u['prev'] : [];
        $who = fn (string $k) => is_numeric($p[$k] ?? null) ? $this->colleague($a, (int) $p[$k]) : null;
        $this->state($a, $key)->set((string) ($p['status'] ?? ''), $who('by'), $who('doneBy'), \is_string($p['since'] ?? null) ? (date_create_immutable($p['since']) ?: null) : null);
    }

    /** @throws Busy if someone else is replying right now */
    public function mayWrite(MailAccount $a, string $key, Member $me): void
    {
        $w = $this->em->getRepository(MailThreadState::class)->findOneBy(['account' => $a, 'threadKey' => $key])?->writer();
        if (null !== $w && $w !== $me) {
            throw new Busy($w->getFirstName());
        }
    }

    /** Returns true if this took over an open conversation */
    public function startReply(MailAccount $a, string $key, Member $me): bool
    {
        $this->mayWrite($a, $key, $me);
        $s = $this->state($a, $key);
        $s->lock($me);
        if ('open' !== $this->status($s)) {
            return false;
        }
        $s->work($me);

        return true;
    }

    /** $free: nothing written, so the conversation is open again */
    public function stopReply(MailAccount $a, string $key, Member $me, bool $free): void
    {
        $s = $this->state($a, $key);
        if (null === $s->writer() || $s->writer() === $me) {
            $s->unlock();
        }
        if ($free && MailThreadState::WORK === $s->getStatus() && $s->getPerson() === $me) {
            $s->open();
        }
    }

    public function replied(MailAccount $a, string $key, Member $me): void
    {
        $this->stopReply($a, $key, $me, false);
        $s = $this->state($a, $key);
        if (MailThreadState::DONE !== $s->getStatus() && 'open' === $this->status($s)) {
            $s->work($me);
        }
    }

    /**
     * If a done conversation shows up in the inbox, the customer has written again, so it comes back.
     *
     * @param list<array<string, mixed>> $threads
     *
     * @param bool $whole the list is complete and may determine the number of open ones
     *
     * @return array{threads: list<array<string, mixed>>, open: int, back: bool} back: earlier mails came back too, the list must be reloaded
     */
    public function inbox(MailAccount $a, array $threads, Member $me, bool $whole = true): array
    {
        $states = $this->states($a, $threads);
        $back = false;
        foreach ($threads as $i => $t) {
            $s = $states[$t['thread']] ?? null;
            if (null !== $s && MailThreadState::DONE === $s->getStatus()) {
                // Marked as done just now, while the list was loading: nothing has come back then
                if (!$this->mail->gateway($a)->exist($a, 'INBOX', $t['uids'])) {
                    unset($threads[$i]);
                    continue;
                }
                $p = $s->getPerson();
                null !== $p && $this->mail->canUse($p, $a) && !$this->isAway($p) ? $s->set(MailThreadState::WORK, $p, null) : $s->open();
                $back = $this->bringBack($a, $t) || $back;
            }
        }
        $threads = array_values($threads);
        $sent = $this->sent($a);
        $open = 0;
        foreach ($threads as &$t) {
            $t['state'] = $this->json($states[$t['thread']] ?? null, $a, $me, self::answered($t, $sent));
            $open += 'open' === $t['state']['status'] ? 1 : 0;
        }
        unset($t);
        if ($whole) {
            $a->setUnread($open);
        }

        return ['threads' => $threads, 'open' => $open, 'back' => $back];
    }

    /**
     * @param list<array<string, mixed>> $threads
     *
     * @return list<array<string, mixed>> most recently done first
     */
    public function finished(MailAccount $a, array $threads, Member $me): array
    {
        $states = $this->states($a, $threads);
        $out = [];
        foreach ($threads as $t) {
            $s = $states[$t['thread']] ?? null;
            if (null !== $s && MailThreadState::DONE === $s->getStatus()) {
                $out[] = $t + ['state' => $this->json($s, $a, $me, false)];
            }
        }
        usort($out, static fn (array $x, array $y) => strcmp($y['state']['since'], $x['state']['since']));

        return $out;
    }

    public function refresh(MailAccount $a, Member $anyone): void
    {
        $this->inbox($a, Threads::group($this->mail->gateway($a)->list($a, 'INBOX', 1, self::INBOX, 'all', '')['items']), $anyone);
    }

    /**
     * $see: the person opened it themselves.
     *
     * @return array<string, mixed>
     */
    public function one(MailAccount $a, string $key, Member $me, bool $answered, bool $see): array
    {
        $s = $this->em->getRepository(MailThreadState::class)->findOneBy(['account' => $a, 'threadKey' => $key]);
        $j = $this->json($s, $a, $me, $answered);
        if ($see && $j['news']) {
            $s?->seeTaken();
        }

        return $j;
    }


    /** @return array<string, mixed> */
    private function json(?MailThreadState $s, MailAccount $a, Member $me, bool $answered): array
    {
        $status = null === $s ? 'open' : $this->status($s);
        $p = 'open' === $status ? null : $s?->getPerson();
        $writer = $s?->writer();

        return [
            'status' => $status, 'by' => $p?->getId(), 'since' => $s?->getSince()->format(DATE_ATOM) ?? '',
            'doneBy' => 'done' === $status ? $s?->getDoneBy()?->getId() : null,
            'live' => $writer?->getId(), 'away' => 'work' === $status && null !== $p && $this->isAway($p), 'answered' => $answered,
            'from' => 'work' === $status ? $s?->getTakenFrom()?->getId() : null,
            'news' => 'work' === $status && $s?->getTakenFrom() === $me && !$s->isTakenSeen(),
        ];
    }

    private function status(MailThreadState $s): string
    {
        return MailThreadState::WORK === $s->getStatus() && (null === $s->getPerson() || !$this->mail->canUse($s->getPerson(), $s->getAccount())) ? 'open' : $s->getStatus();
    }

    /**
     * @param list<array<string, mixed>> $threads
     *
     * @return array<string, MailThreadState>
     */
    private function states(MailAccount $a, array $threads): array
    {
        $out = [];
        foreach ($this->em->getRepository(MailThreadState::class)->findBy(['account' => $a, 'threadKey' => array_column($threads, 'thread')]) as $s) {
            $out[$s->getThreadKey()] = $s;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> most recently sent */
    private function sent(MailAccount $a): array
    {
        $f = $this->mail->special($a, 'se');

        return null === $f ? [] : $this->mail->gateway($a)->list($a, $f, 1, 100, 'all', '')['items'];
    }

    /**
     * @param array<string, mixed>       $t
     * @param list<array<string, mixed>> $sent
     */
    private static function answered(array $t, array $sent): bool
    {
        foreach ($sent as $m) {
            if ($m['date'] > $t['date'] && Threads::belongs($m, [$t], $t['thread'])) {
                return true;
            }
        }

        return false;
    }

    private function isAway(Member $m): bool
    {
        $today = Clock::today();
        $this->away ??= $this->presence->away($today, $today->modify('+1 day'));

        return isset($this->away[$m->getId().'|'.$today->format('Y-m-d')]);
    }

    private function colleague(MailAccount $a, int $id): ?Member
    {
        $m = $this->em->find(Member::class, $id);

        return null !== $m && $this->mail->canUse($m, $a) ? $m : null;
    }

    /**
     * @param list<int> $uids
     *
     * @return Move
     */
    private function move(MailAccount $a, string $key, string $from, array $uids, string $to): array
    {
        $g = $this->mail->gateway($a);
        $first = $uids ? $g->message($a, $from, $uids[0], false) : null;
        if (null !== $first) {
            foreach ($g->findBySubject($a, $from, Threads::normSubject((string) $first['subject'])) as $m) {
                if (Threads::belongs($m, [$first], $key)) {
                    $uids[] = (int) $m['uid'];
                }
            }
        }
        $uids = array_values(array_unique($uids));

        return ['folder' => $to, 'from' => $from, 'uids' => $uids && $from !== $to ? $g->move($a, $from, $uids, $to) : []];
    }

    /**
     * @param array<string, mixed> $t
     */
    private function bringBack(MailAccount $a, array $t): bool
    {
        $g = $this->mail->gateway($a);
        $archive = $this->mail->special($a, 'ar');
        if (null === $archive) {
            return false;
        }
        $uids = [];
        foreach ($g->findBySubject($a, $archive, Threads::normSubject((string) $t['subject'])) as $m) {
            if (Threads::belongs($m, [$t], $t['thread'])) {
                $uids[] = (int) $m['uid'];
            }
        }

        return $uids && [] !== $g->move($a, $archive, $uids, 'INBOX');
    }
}
