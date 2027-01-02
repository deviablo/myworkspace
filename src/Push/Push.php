<?php

declare(strict_types=1);

namespace App\Push;

use App\Calendar\CalendarView;
use App\Calendar\Recurrence;
use App\Calendar\Workdays;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\PushDevice;
use App\Entity\PushMessage;
use App\Language\Format;
use App\Mail\MailService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends what is due on every run of the cron job. Who gets what is recorded before sending: if a run aborts,
 * a notification may be lost at worst, but never arrives twice. Anything more than 15 minutes late is dropped.
 */
final class Push
{
    public const LATE = 15;
    /** How long the push service keeps news for a device that is switched off. Short, because nothing can be recalled from there */
    private const KEEP = 14400;
    public const KINDS = ['remind', 'invite', 'booking', 'mail'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CalendarView $view,
        private readonly MailService $mail,
        private readonly Courier $courier,
        private readonly PushDevices $devices,
        private readonly TranslatorInterface $t,
        private readonly Format $format,
    ) {}

    /** @return int number of deliveries sent */
    public function run(\DateTimeImmutable $now): int
    {
        $this->reminders($now);

        return $this->deliver($now);
    }

    private function reminders(\DateTimeImmutable $now): void
    {
        foreach ($this->receivers('remind') as $m) {
            foreach ($this->view->mine($m, $now->setTime(0, 0)->modify('-1 day'), $now->setTime(0, 0)->modify('+9 days')) as $e) {
                if ($e['cancelled'] || null === $e['reminder']) {
                    continue;
                }
                $start = (new \DateTimeImmutable($e['day']))->setTime(0, $e['start']);
                $at = $start->modify('-'.$e['reminder'].' minutes');
                if ($at > $now || $at <= $now->modify('-'.self::LATE.' minutes')) {
                    continue;
                }
                $ref = 'r'.$e['id'].'|'.$start->format('Ymd|Hi').'|'.$e['reminder'];
                $ev = $this->em->find(Event::class, $e['id']);
                if (null === $ev || $ev->getUpdatedAt() > $at || null !== $this->em->getRepository(PushMessage::class)->findOneBy(['member' => $m, 'ref' => $ref])) {
                    continue;
                }
                $this->em->persist(new PushMessage($m, 'remind', $ref, $ev, ['day' => $e['day'], 'start' => $e['start']], $at));
            }
        }
        $this->em->flush();
    }

    public function newMail(MailAccount $a, \DateTimeImmutable $now): void
    {
        $who = array_filter($this->receivers('mail'), fn (Member $m) => $this->mail->canUse($m, $a));
        if (!$who) {
            $a->setPushUid(null);

            return;
        }
        $since = $a->getPushUid();
        $res = $this->mail->gateway($a)->inboxSince($a, $since);
        $a->setPushUid($res['max']);
        $new = null === $since ? [] : array_values(array_filter($res['items'], static fn (array $m) => !$m['seen'] && 0 !== strcasecmp((string) $m['fromAddr'], $a->getAddress())));
        if (!$new) {
            return;
        }
        $from = array_values(array_unique(array_map(static fn (array $m) => mb_substr((string) ($m['from'] ?: $m['fromAddr']), 0, 80), $new)));
        foreach ($who as $m) {
            $ref = 'm'.$a->getId().'|'.$res['max'];
            if (null === $this->em->getRepository(PushMessage::class)->findOneBy(['member' => $m, 'ref' => $ref])) {
                $this->em->persist(new PushMessage($m, 'mail', $ref, null, ['box' => $a->getId(), 'n' => \count($new), 'uid' => (int) $new[0]['uid'], 'from' => \array_slice($from, 0, 3)], $now));
            }
        }
    }

    private function deliver(\DateTimeImmutable $now): int
    {
        $jobs = $of = [];
        $edge = $now->modify('-'.self::LATE.' minutes');
        foreach ($this->em->getRepository(PushMessage::class)->findBy(['doneAt' => null], ['dueAt' => 'ASC', 'id' => 'ASC']) as $msg) {
            $m = $msg->getMember();
            $text = $msg->getDueAt() > $edge && $m->wantsPush($msg->getKind()) ? $this->text($msg, $now) : null;
            foreach (null === $text ? [] : $this->devices->of($m) as $d) {
                if ($msg->has($d)) {
                    continue;
                }
                $msg->gave($d);
                $jobs[] = $this->job($d, $text, 'remind' === $msg->getKind() ? max(60, $msg->getDueAt()->getTimestamp() - $edge->getTimestamp()) : self::KEEP, 'remind' === $msg->getKind());
                $of[] = [$msg, $d];
            }
            $msg->done($now);
        }
        $this->em->flush();
        $n = 0;
        foreach ($this->courier->send($jobs) as $i => $res) {
            [$msg, $d] = $of[$i];
            if (Courier::GONE === $res) {
                $this->em->remove($d);
            } elseif (Courier::RETRY === $res) {
                $msg->again($d);
            }
            $n += Courier::OK === $res ? 1 : 0;
        }
        $this->em->flush();

        return $n;
    }

    public function test(PushDevice $d): bool
    {
        $say = $this->say($d->getMember());
        $res = $this->courier->send([$this->job($d, ['title' => $say('push.test_title'), 'body' => $say('push.test_body'), 'url' => '/settings/calendar', 'tag' => 'test', 'test' => true], 60, true)])[0];
        if (Courier::GONE === $res) {
            $this->devices->remove($d);
        }

        return Courier::OK === $res;
    }

    /**
     * @param array<string, mixed> $text
     *
     * @return array{device: PushDevice, body: string, ttl: int, urgent: bool, topic: string}
     */
    private function job(PushDevice $d, array $text, int $ttl, bool $urgent): array
    {
        return ['device' => $d, 'body' => (string) json_encode($text + ['lang' => $d->getMember()->getLanguage()], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), 'ttl' => $ttl, 'urgent' => $urgent, 'topic' => substr(hash('sha256', (string) $text['tag']), 0, 32)];
    }

    /** @return list<Member> who wants this kind and has a device for it */
    private function receivers(string $kind): array
    {
        $all = $this->em->createQuery('SELECT m FROM '.Member::class.' m WHERE EXISTS (SELECT d.id FROM '.PushDevice::class.' d WHERE d.member = m) ORDER BY m.id')->getResult();

        return array_values(array_filter($all, static fn (Member $m) => $m->wantsPush($kind)));
    }

    /** @return \Closure(string, array<string, string|int>=): string */
    private function say(Member $m): \Closure { return fn (string $k, array $p = []): string => $this->t->trans($k, $p, null, $m->getLanguage()); }

    /** @return array<string, mixed>|null what the lock screen shows; null if it no longer applies */
    private function text(PushMessage $msg, \DateTimeImmutable $now): ?array
    {
        $m = $msg->getMember();
        $say = $this->say($m);
        $d = $msg->getData();
        $tag = substr(hash('sha256', $msg->getRef().$msg->getMember()->getId()), 0, 16);
        if ('mail' === $msg->getKind()) {
            $a = $this->em->find(MailAccount::class, (int) $d['box']);
            if (null === $a || !$this->mail->canUse($m, $a)) {
                return null;
            }
            $one = 1 === $d['n'];

            return ['title' => $one ? $d['from'][0] : $say('push.mails', ['%n%' => (string) $d['n']]), 'body' => $one ? $say('push.mail', ['%box%' => $a->getName()]) : implode(', ', $d['from']).' · '.$a->getName(), 'url' => '/mail?box='.$a->getId().($one ? '&uid='.$d['uid'] : ''), 'tag' => $tag];
        }
        $ev = $msg->getEvent();
        $mine = null === $ev ? null : $this->em->getRepository(EventAttendee::class)->findOneBy(['event' => $ev, 'member' => $m]);
        if (null === $ev || ($ev->getOwner() !== $m && null === $mine)) {
            return null;
        }
        $what = $d['what'] ?? 'remind';
        if ('remind' === $what) {
            $day = new \DateTimeImmutable((string) $d['day']);
            $left = (int) ceil(($day->setTime(0, (int) $d['start'])->getTimestamp() - $now->getTimestamp()) / 60);
            if (null !== $ev->getCancelledAt() || $ev->getStart() !== $d['start'] || !Recurrence::on($ev, $day, Workdays::state($this->em)) || true === $mine?->isOut($day)) {
                return null;
            }
        } else {
            if (isset($d['by']) && true !== $this->em->getRepository(EventAttendee::class)->findOneBy(['event' => $ev, 'member' => $d['by']])?->isOut(new \DateTimeImmutable((string) $d['day']))
                || isset($d['guest']) && 'no' !== $this->em->find(EventGuest::class, (int) $d['guest'])?->getStatus()) {
                return null;
            }
            $next = isset($d['day']) ? new \DateTimeImmutable((string) $d['day']) : null;
            foreach (null === $next ? Recurrence::occurrences($ev, $now->setTime(0, 0), $now->modify('+2 years'), Workdays::state($this->em)) : [] as [$s]) {
                if ('invite' !== $msg->getKind() || true !== $mine?->isOut($s)) {
                    $next = $s;
                    break;
                }
            }
            if (null === $next || ('invite' === $msg->getKind() && (null === $mine || $mine->isDismissed() || ('cancelled' !== $what && !$mine->getNews())))) {
                return null;
            }
            $day = $next->setTime(0, 0);
            $left = 0;
        }
        $time = \sprintf('%d:%02d', intdiv($ev->getStart(), 60), $ev->getStart() % 60);
        $when = $this->format->day($day, $m->getLanguage()).', '.$time;
        $who = $ev->isPrivate() ? '' : (string) ($d['who'] ?? '');
        $body = match (true) {
            'remind' === $what => implode(' · ', array_filter([$ev->isPrivate() ? '' : $time, $this->in($say, $left), $ev->isPrivate() ? '' : $ev->getLocation()])),
            'invited' === $what => ('' === $who ? $say('push.invited') : $say('push.invited_by', ['%name%' => $who])).' · '.$when,
            'changed' === $what => implode(', ', array_map(static fn (string $n) => $say('push.new_'.$n), $d['news'] ?? [])).' · '.$when,
            'booked' === $what => $say('push.booked').' · '.$when,
            'declined' === $what => ('' === $who ? $say('push.declined') : $say('push.declined_by', ['%name%' => $who])).' · '.$when,
            default => ('' === $who ? $say('push.cancelled') : $say('push.declined_by', ['%name%' => $who])).' · '.$when,
        };

        return ['title' => $ev->isPrivate() ? $say('push.private', ['%time%' => $time]) : $ev->getTitle(), 'body' => mb_substr($body, 0, 400), 'url' => '/calendar?event='.$ev->getId().'&day='.$day->format('Y-m-d'), 'tag' => $tag, 'key' => 'remind' === $what ? $ev->getId().'|'.$day->format('Y-m-d').'|'.$ev->getStart() : $tag];
    }

    /** @param \Closure(string, array<string, string|int>=): string $say */
    private function in(\Closure $say, int $m): string
    {
        return match (true) {
            $m <= 0 => $say('push.now'),
            $m < 60 => $say('push.minutes', ['%count%' => $m]),
            $m < 1440 => $say('push.hours', ['%count%' => (int) round($m / 60)]),
            default => $say('push.days', ['%count%' => (int) round($m / 1440)]),
        };
    }
}
