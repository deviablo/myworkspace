<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Language\Format;
use App\Language\Languages;
use App\Mail\MailService;
use App\Mail\Signature;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Invites guests by email. Replies arrive through the links or as a reply from the calendar app in the mailbox. */
final class GuestInvites
{
    private const BERLIN = ['BEGIN:VTIMEZONE', 'TZID:Europe/Berlin',
        'BEGIN:DAYLIGHT', 'TZOFFSETFROM:+0100', 'TZOFFSETTO:+0200', 'TZNAME:CEST', 'DTSTART:19700329T020000', 'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU', 'END:DAYLIGHT',
        'BEGIN:STANDARD', 'TZOFFSETFROM:+0200', 'TZOFFSETTO:+0100', 'TZNAME:CET', 'DTSTART:19701025T030000', 'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', 'END:STANDARD', 'END:VTIMEZONE'];

    private const MAX_REPLY = 2_000_000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailService $mail,
        private readonly TranslatorInterface $t,
        private readonly Format $format,
        private readonly \App\Push\PushQueue $push,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.cache_dir%')] private readonly string $varDir = '',
    ) {}

    /** @return list<EventGuest> */
    public function guests(Event $ev): array
    {
        return $this->em->getRepository(EventGuest::class)->findBy(['event' => $ev], ['id' => 'ASC']);
    }

    public function able(Member $m): bool { return null !== $this->mail->main($m); }

    /**
     * Guests only have to reply again if the time is new.
     *
     * @param list<array{email: string, name?: string}>|null $wanted null = leave guests unchanged
     *
     * @return string|null error message if mails were not sent
     */
    public function sync(Event $ev, ?array $wanted, bool $changed, bool $moved, string $baseUrl, ?\DateTimeImmutable $skipped = null): ?string
    {
        $current = $this->guests($ev);
        $byMail = [];
        foreach ($current as $g) {
            $byMail[$g->getEmail()] = $g;
        }
        $new = [];
        $removed = [];
        if (null !== $wanted) {
            $keep = [];
            foreach ($wanted as $w) {
                $addr = mb_strtolower(trim((string) $w['email']));
                if (\strlen($addr) > 200 || !filter_var($addr, FILTER_VALIDATE_EMAIL) || isset($keep[$addr])) {
                    continue;
                }
                $keep[$addr] = true;
                if (isset($byMail[$addr])) {
                    if (isset($w['name']) && '' !== trim((string) $w['name'])) {
                        $byMail[$addr]->setName((string) $w['name']);
                    }
                    continue;
                }
                $g = new EventGuest($ev, $addr, (string) ($w['name'] ?? ''), bin2hex(random_bytes(16)));
                $g->setLanguage($ev->getOwner()->getLanguage());
                $this->em->persist($g);
                $new[] = $g;
            }
            foreach ($current as $g) {
                if (!isset($keep[$g->getEmail()])) {
                    $removed[] = $g;
                }
            }
        }
        $all = array_values(array_filter([...$current, ...$new], static fn (EventGuest $g) => !\in_array($g, $removed, true)));
        if (!$all && !$removed) {
            $this->em->flush();

            return null;
        }
        foreach ($moved ? $current : [] as $g) {
            $g->reset();
        }
        // Nobody invited yet: use the current main mailbox. Otherwise keep the previous one, calendars recognise the event by it
        if (!$current) {
            $ev->setGuestAccount(null);
        }
        $account = $this->sender($ev);
        if (null === $account) {
            foreach ($removed as $g) {
                $this->em->remove($g);
            }
            $this->em->flush();

            return !$all ? null : 'event.no_mailbox';
        }
        if ($changed && $current) {
            $ev->bumpSequence();
        }
        $this->em->flush();
        $errors = 0;
        $toSend = $changed ? $all : $new;
        foreach ($toSend as $g) {
            $errors += $this->sendTo($ev, $account, $g, 'REQUEST', $baseUrl, $skipped) ? 0 : 1;
        }
        foreach ($removed as $g) {
            $errors += $this->sendTo($ev, $account, $g, 'CANCEL', $baseUrl) ? 0 : 1;
            $this->em->remove($g);
        }
        $this->em->flush();

        return $errors ? 'event.not_sent' : null;
    }

    public function cancelAll(Event $ev, string $baseUrl): void
    {
        $account = $this->guests($ev) ? $this->sender($ev) : null;
        if (null === $account) {
            return;
        }
        $ev->bumpSequence();
        foreach ($this->guests($ev) as $g) {
            $this->sendTo($ev, $account, $g, 'CANCEL', $baseUrl);
        }
        $this->em->flush();
    }

    public function confirmBooking(Event $ev, EventGuest $g, string $introHtml, string $baseUrl): bool
    {
        $account = $this->sender($ev);
        if (null === $account) {
            $this->em->flush();

            return false;
        }
        $token = bin2hex(random_bytes(16));
        $g->newToken($token);
        $this->em->flush();
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $html = $introHtml.'<p><a href="'.$e($baseUrl.'/reply/'.$token.'?s=no').'" style="color:#77746b">'.$e($this->t->trans('reply.cancel', [], null, $g->getLanguage())).'</a></p>'.Signature::mail($account->getSignature());
        try {
            return $this->mail->send($account, $ev->getOwner(), [
                'to' => [$g->address()], 'cc' => [], 'bcc' => [], 'subject' => $this->t->trans('guest_mail.subject_booked', ['%title%' => $this->title($ev, $g)], null, $g->getLanguage()), 'html' => $html,
                'extra' => [['name' => $this->t->trans('guest_mail.file', [], null, $g->getLanguage()), 'mime' => 'text/calendar; method=REQUEST; charset=UTF-8', 'data' => $this->ics($ev, $account, 'REQUEST', $g)]],
            ])['sent'];
        } catch (\Throwable) {
            return false;
        }
    }

    /** If the guest booked the event themselves, it is gone */
    public function declinedBooking(Event $ev, EventGuest $g, string $baseUrl = ''): void
    {
        if ('no' === $g->getStatus() && null === $ev->getCancelledAt()) {
            $this->push->event($ev->getOwner(), 'booking', $ev->isBooked() ? 'cancelled' : 'declined', $ev, ['who' => $g->getName() ?: $g->getEmail(), 'guest' => $g->getId()]);
            foreach ($ev->isBooked() ? $this->em->getRepository(\App\Entity\EventAttendee::class)->findBy(['event' => $ev]) : [] as $a) {
                if (!$a->isOut($ev->getStartsAt())) {
                    $this->push->event($a->getMember(), 'invite', 'cancelled', $ev);
                }
            }
        }
        if ($ev->isBooked() && 'no' === $g->getStatus() && null === $ev->getCancelledAt()) {
            $ev->cancel();
            $this->notifyOwner($ev, 'guest_mail.subject_cancel', 'guest_mail.cancelled', $g->getName() ?: $g->getEmail(), $baseUrl);
        }
    }

    public function notifyOwner(Event $ev, string $subject, string $text, string $who, string $baseUrl): bool
    {
        $account = $this->sender($ev);
        if (null === $account) {
            return false;
        }
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $lang = $ev->getOwner()->getLanguage();
        $html = '<p>'.$e($this->t->trans($text, ['%name%' => $who], null, $lang)).'</p><p><b>'.$e($ev->getTitle()).'</b><br>'.$e($this->when($ev, $lang)).('' !== $ev->getLocation() ? '<br>'.$e($ev->getLocation()) : '').'</p>'
            .('' !== $ev->getNote() ? '<p>'.nl2br($e($ev->getNote())).'</p>' : '').('' !== $baseUrl ? '<p><a href="'.$e($baseUrl.'/calendar').'">'.$e($this->t->trans('guest_mail.open', [], null, $lang)).'</a></p>' : '');
        try {
            return $this->mail->send($account, $ev->getOwner(), ['to' => [$account->getAddress()], 'cc' => [], 'bcc' => [], 'subject' => $this->t->trans($subject, ['%title%' => $ev->getTitle()], null, $lang), 'html' => $html])['sent'];
        } catch (\Throwable) {
            return false;
        }
    }

    private function sender(Event $ev): ?MailAccount
    {
        $a = $ev->getGuestAccount();
        if (null !== $a && $this->mail->canUse($ev->getOwner(), $a) && !$a->isShared()) {
            return $a;
        }
        $a = $this->mail->main($ev->getOwner());
        $ev->setGuestAccount($a);

        return $a;
    }

    private function sendTo(Event $ev, MailAccount $account, EventGuest $g, string $method, string $baseUrl, ?\DateTimeImmutable $skipped = null): bool
    {
        try {
            return $this->trySend($ev, $account, $g, $method, $baseUrl, $skipped);
        } catch (\Throwable) {
            return false;
        }
    }

    private function trySend(Event $ev, MailAccount $account, EventGuest $g, string $method, string $baseUrl, ?\DateTimeImmutable $skipped): bool
    {
        $token = bin2hex(random_bytes(16));
        $g->newToken($token);
        $this->em->flush();
        $lang = $g->getLanguage();
        $say = fn (string $k, array $p = []) => $this->t->trans('guest_mail.'.$k, $p, null, $lang);
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        [$subject, $text] = match (true) {
            'CANCEL' === $method => ['subject_cancel', 'cancelled'],
            $ev->getSequence() > 0 => ['subject_change', 'changed'],
            default => ['subject_invite', 'invites'],
        };
        $title = $this->title($ev, $g);
        $subject = $say($subject, ['%title%' => $title]);
        $html = '<p>'.$e($say($text, ['%name%' => $ev->getOwner()->getName()])).'</p><p><b>'.$e($title).'</b><br>'.$e($this->when($ev, $lang));
        if ('CANCEL' === $method) {
            $html .= '</p>';
        } else {
            $link = fn (string $s) => '<a href="'.$e($baseUrl.'/reply/'.$token.'?s='.$s).'" style="display:inline-block;padding:8px 16px;margin:0 6px 6px 0;border-radius:8px;border:1px solid #d6d4cf;background-color:#ffffff;color:#1b1b1a;text-decoration:none">'.$e($this->t->trans('reply.'.$s, [], null, $lang)).'</a>';
            $html .= ('' !== $ev->getLocation() ? '<br>'.$e($ev->getLocation()) : '').'</p>'
                .(null !== $skipped ? '<p>'.$e($say('skipped', ['%day%' => $this->format->date($skipped, $lang)])).'</p>' : '')
                .'<p>'.$link('yes').($ev->isBooked() ? '' : $link('maybe')).$link('no').'</p>';
        }
        $res = $this->mail->send($account, $ev->getOwner(), [
            'to' => [$g->address()], 'cc' => [], 'bcc' => [], 'subject' => $subject, 'html' => $html.Signature::mail($account->getSignature()),
            'extra' => [['name' => $say('CANCEL' === $method ? 'file_cancel' : 'file'), 'mime' => 'text/calendar; method='.$method.'; charset=UTF-8', 'data' => $this->ics($ev, $account, $method, $g)]],
        ]);

        return $res['sent'];
    }

    public function when(Event $ev, ?string $lang = null): string
    {
        $say = fn (string $k, array $p = []) => $this->t->trans('guest_mail.'.$k, $p, null, $lang);
        $when = $say('when', ['%day%' => $this->format->full($ev->getStartsAt(), $lang), '%span%' => Format::span($ev->getStart(), $ev->getMinutes())]);
        if ('' === $ev->getRepeat()) {
            return $when;
        }
        $days = Recurrence::weekdays($ev);
        $rhythm = $say('daily' === $ev->getRepeat() && $days ? 'weekly' : $ev->getRepeat()).($days ? ', '.$this->format->weekdays($days, $lang) : '');
        if (!$ev->isPrivate()) {
            $rhythm .= ', '.$say('no_holidays');
        }

        return $when.' ('.(null !== $ev->getRepeatUntil() ? $say('until', ['%rhythm%' => $rhythm, '%date%' => $this->format->date($ev->getRepeatUntil(), $lang)]) : $rhythm).')';
    }

    /** Title as the guest sees it: what the host knows as "Erstberatung mit Mara Lind" is "Erstberatung mit Anna Kern" for Mara */
    public function title(Event $ev, EventGuest $g, bool $host = true): string
    {
        $title = $ev->getTitle();
        foreach ($ev->isBooked() && '' !== $g->getName() ? Languages::ALL : [] as $lang) {
            $tail = $this->t->trans('booking.event_title', ['%topic%' => '', '%name%' => $g->getName()], null, $lang);
            if (str_ends_with($title, $tail) && $title !== $tail) {
                $topic = substr($title, 0, -\strlen($tail));

                return $host ? $this->t->trans('booking.event_title', ['%topic%' => $topic, '%name%' => $ev->getOwner()->getName()], null, $g->getLanguage()) : $topic;
            }
        }

        return $title;
    }

    /** Without a sending account: a plain entry to save, nobody is asked for an answer */
    public function ics(Event $ev, ?MailAccount $from, string $method, ?EventGuest $only = null): string
    {
        $utc = static fn (\DateTimeImmutable $d) => $d->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        // Series need a time zone, otherwise they shift by an hour after the clocks change
        $series = '' !== $ev->getRepeat();
        $state = Workdays::state($this->em);
        $first = ($series ? Recurrence::first($ev, $state) : null) ?? $ev->getStartsAt();
        $at = static fn (string $name, \DateTimeImmutable $d) => $series ? $name.';TZID=Europe/Berlin:'.$d->format('Ymd\THis') : $name.':'.$utc($d);
        $txt = static fn (string $s) => str_replace(['\\', ';', ',', "\r\n", "\r", "\n"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $s);
        $cn = static fn (string $s) => '"'.str_replace('"', "'", (string) preg_replace('/[[:cntrl:]]+/u', ' ', $s)).'"';
        $partstat = ['open' => 'NEEDS-ACTION', 'yes' => 'ACCEPTED', 'maybe' => 'TENTATIVE', 'no' => 'DECLINED'];
        $l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//My Workspace//Calendar//'.strtoupper($ev->getOwner()->getLanguage()), 'CALSCALE:GREGORIAN', 'METHOD:'.$method,
            ...($series ? self::BERLIN : []), 'BEGIN:VEVENT', 'UID:'.$ev->getIcalUid(), 'SEQUENCE:'.$ev->getSequence(), 'DTSTAMP:'.$utc(new \DateTimeImmutable()),
            $at('DTSTART', $first), $at('DTEND', $first->setTime(0, $ev->getStart() + $ev->getMinutes())), 'SUMMARY:'.$txt(null === $only ? $ev->getTitle() : $this->title($ev, $only))];
        if ('' !== $ev->getLocation()) {
            $l[] = 'LOCATION:'.$txt($ev->getLocation());
        }
        if ($series) {
            $day = $ev->getMonthDay();
            $month = (int) $ev->getStartsAt()->format('n');
            $last = $day > 28 ? ';BYMONTHDAY='.implode(',', range(28, $day)).';BYSETPOS=-1' : '';
            $days = Recurrence::weekdays($ev);
            $by = $days ? ';WKST=MO;BYDAY='.implode(',', array_map(static fn (int $d) => ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'][$d], $days)) : '';
            $l[] = 'RRULE:'.['daily' => $days ? 'FREQ=WEEKLY'.$by : 'FREQ=DAILY', 'weekly' => 'FREQ=WEEKLY'.$by, 'biweekly' => 'FREQ=WEEKLY;INTERVAL=2'.$by, 'monthly' => 'FREQ=MONTHLY'.$last, 'yearly' => 'FREQ=YEARLY'.(29 === $day && 2 === $month ? ';BYMONTH=2'.$last : '')][$ev->getRepeat()]
                .(null !== $ev->getRepeatUntil() ? ';UNTIL='.$utc($ev->getRepeatUntil()->setTime(23, 59, 59)) : '');
            // A calendar file knows no public holidays, so they are listed for the next years
            $skipped = array_map(static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'), Recurrence::skipped($ev, max($ev->getStartsAt(), new \DateTimeImmutable('today'))->modify('+3 years'), $state));
            foreach (array_unique([...$ev->getExdates(), ...$skipped]) as $x) {
                $x = new \DateTimeImmutable($x);
                if (!$days || \in_array(Weekdays::of($x), $days, true)) {
                    $l[] = $at('EXDATE', $x->setTime(0, $ev->getStart()));
                }
            }
        }
        if (null !== $from) {
            $l[] = 'ORGANIZER;CN='.$cn($ev->getOwner()->getName()).':mailto:'.$from->getAddress();
        }
        foreach (null !== $from ? $this->guests($ev) : [] as $g) {
            if (null !== $only && $g !== $only && 'CANCEL' === $method) {
                continue;
            }
            $l[] = 'ATTENDEE;CN='.$cn($g->getName() ?: $g->getEmail()).';ROLE=REQ-PARTICIPANT;PARTSTAT='.$partstat[$g->getStatus()].';RSVP=TRUE:mailto:'.$g->getEmail();
        }
        $l[] = 'STATUS:'.('CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED');
        $l[] = 'END:VEVENT';
        $l[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $l))."\r\n";
    }

    /** Folds lines after 75 bytes (continuations start with a space) without splitting UTF-8 characters */
    private static function fold(string $line): string
    {
        $out = '';
        $cur = '';
        foreach (mb_str_split($line) as $ch) {
            if (\strlen($cur) + \strlen($ch) > ('' === $out ? 75 : 74)) {
                $out .= ('' === $out ? '' : "\r\n ").$cur;
                $cur = '';
            }
            $cur .= $ch;
        }

        return $out.('' === $out ? '' : "\r\n ").$cur;
    }

    /**
     * Processes replies from calendar apps (METHOD:REPLY) in the inboxes of the sending accounts. Per account, only mails that are new
     * since the last run are opened (the last 40 the first time); they are matched by the UID in the calendar part, not by subject.
     * Each mail is recorded as processed beforehand: if a run dies on it, the next one continues after it.
     */
    public function processReplies(?float $until = null): int
    {
        $accounts = $this->em->createQuery('SELECT DISTINCT IDENTITY(e.guestAccount) FROM '.Event::class.' e JOIN '.EventGuest::class.' g WITH g.event = e WHERE e.cancelledAt IS NULL AND e.guestAccount IS NOT NULL AND (e.endsAt >= :since OR e.recurrence <> :none)')
            ->setParameters(['since' => new \DateTimeImmutable('-1 day'), 'none' => ''])->getSingleColumnResult();
        $seen = $this->replyState();
        $n = 0;
        foreach ($accounts as $id) {
            if (null !== $until && microtime(true) > $until) {
                break;
            }
            $a = $this->em->find(MailAccount::class, (int) $id);
            if (null === $a) {
                continue;
            }
            $last = (int) ($seen[$a->getId()] ?? 0);
            try {
                $g = $this->mail->gateway($a);
                $items = $g->list($a, 'INBOX', 1, 40, 'all', '')['items'];
                // Mailbox was renumbered (new UIDVALIDITY): check everything visible
                if ($items && max(array_map(static fn ($i) => (int) $i['uid'], $items)) < $last) {
                    $last = 0;
                }
                // Oldest first, so later replies override earlier ones
                usort($items, static fn (array $x, array $y) => $x['uid'] <=> $y['uid']);
                foreach ($items as $item) {
                    $uid = (int) $item['uid'];
                    if ($uid <= $last) {
                        continue;
                    }
                    if (null !== $until && microtime(true) > $until) {
                        break;
                    }
                    $seen[$a->getId()] = $uid;
                    $this->saveReplyState($seen);
                    $msg = $g->message($a, 'INBOX', $uid, false, self::MAX_REPLY, true);
                    foreach ($msg['attachments'] ?? [] as $att) {
                        $kind = strtolower(($att['mime'] ?? '').' '.($att['name'] ?? ''));
                        if (!str_contains($kind, 'calendar') && !str_contains($kind, '.ics')) {
                            continue;
                        }
                        $data = (string) $att['data'];
                        $ev = $this->eventFor($data);
                        if (null !== $ev && $ev->getGuestAccount() === $a) {
                            $n += $this->applyReply($ev, $data, (string) $item['fromAddr'], isset($item['date']) ? new \DateTimeImmutable((string) $item['date']) : null);
                        }
                    }
                    $this->em->flush();
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $n;
    }

    private function eventFor(string $ics): ?Event
    {
        $ics = (string) preg_replace("/\r?\n[ \t]/", '', $ics);
        if (!preg_match('/^METHOD:REPLY/mi', $ics) || !preg_match('/^UID:(.+)$/mi', $ics, $u)) {
            return null;
        }

        return $this->em->getRepository(Event::class)->findOneBy(['icalUid' => trim($u[1])]);
    }

    /**
     * Applies a REPLY file and returns the number of changed replies.
     * Everyone replies only for themselves: the sender must be the guest. Senders can be forged, so a mail never cancels the event
     * for everyone, not even a booked one. The organiser sees the decline and decides.
     * Replies to an older version of the event, or older than the last reply, do not count.
     */
    public function applyReply(Event $ev, string $ics, string $from, ?\DateTimeImmutable $at = null): int
    {
        $ics = (string) preg_replace("/\r?\n[ \t]/", '', $ics);
        if (!preg_match('/^METHOD:REPLY/mi', $ics) || !preg_match('/^UID:(.+)$/mi', $ics, $u) || trim($u[1]) !== $ev->getIcalUid()) {
            return 0;
        }
        if (preg_match('/^SEQUENCE:(\d+)/mi', $ics, $sq) && (int) $sq[1] < $ev->getSequence()) {
            return 0;
        }
        $map = ['ACCEPTED' => 'yes', 'TENTATIVE' => 'maybe', 'DECLINED' => 'no'];
        $n = 0;
        preg_match_all('/^ATTENDEE[^\r\n]*?PARTSTAT=([A-Za-z-]+)[^\r\n]*?:mailto:([^\s;]+)\s*$/mi', $ics, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            if (mb_strtolower(trim($m[2])) !== mb_strtolower(trim($from))) {
                continue;
            }
            $g = $this->em->getRepository(EventGuest::class)->findOneBy(['event' => $ev, 'email' => mb_strtolower(trim($m[2]))]);
            $s = $map[strtoupper($m[1])] ?? null;
            if (null === $g || null === $s || $g->getStatus() === $s) {
                continue;
            }
            if (null !== $at && null !== $g->getRespondedAt() && $at <= $g->getRespondedAt()) {
                continue;
            }
            $g->respond($s);
            if ('no' === $s) {
                $who = $g->getName() ?: $g->getEmail();
                $this->push->event($ev->getOwner(), 'booking', 'declined', $ev, ['who' => $who, 'guest' => $g->getId()]);
                $ev->setHostNews(['kind' => 'declined', 'who' => $who, 'day' => $ev->getStartsAt()->format('Y-m-d'), 'series' => '']);
            }
            ++$n;
        }

        return $n;
    }

    /** @return array<int, int> last processed UID per account */
    private function replyState(): array
    {
        $f = $this->varDir.'/guest-replies.json';
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;

        return \is_array($d) ? $d : [];
    }

    /** @param array<int, int> $d */
    private function saveReplyState(array $d): void
    {
        @file_put_contents($this->varDir.'/guest-replies.json', json_encode($d));
    }
}
