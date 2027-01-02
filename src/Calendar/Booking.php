<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\Member;
use App\Service\Changes;
use App\Tasks\Clock;
use App\Tasks\Planning;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class Booking
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites, private readonly Planning $planning, private readonly CalendarView $view, private readonly PresenceHistory $presence, private readonly Absences $absences, private readonly TranslatorInterface $t, private readonly \App\Push\PushQueue $push, private readonly BookingLimits $limits, private readonly Changes $changes, private readonly CacheInterface $cache) {}

    public static function hm(int $m): string { return \sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }

    public static function minutes(string $hm): int
    {
        return preg_match('/^(\d{1,2}):(\d{2})$/', trim($hm), $x) ? min(1440, (int) $x[1] * 60 + (int) $x[2]) : 0;
    }

    public static function step(int $duration): int
    {
        return max(15, min(60, $duration));
    }

    /**
     * @return array<string, list<string>> 'Y-m-d' => ['09:00', …]
     */
    public function slots(BookingLink $l): array
    {
        $m = $l->getOwner();
        $now = Clock::now();
        $from = Clock::today()->modify('+'.$l->getLead().' days');
        $to = BookingLink::until($now);
        $busy = $this->busy($m, $from, $to);
        $places = $this->presence->places([$m], $from, $to);
        $between = $this->presence->awayBetween($m, $from, $to);
        $booked = $l->getMaxPerDay() > 0 ? $this->bookedPerDay($l, $from, $to) : [];
        $state = Workdays::state($this->em);
        $step = self::step($l->getDuration());
        $out = [];
        for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            $wd = (int) $d->format('N') - 1;
            $place = $places[$m->getId().'|'.$ymd] ?? null;
            if (!$l->isOpenOn($wd) || Holidays::isHoliday($d, $state) || 'away' === $place || isset($between[$ymd]) || !self::kindsAt($l, $place)
                || ($l->getMaxPerDay() > 0 && ($booked[$ymd] ?? 0) >= $l->getMaxPerDay())) {
                continue;
            }
            [$open, $close] = $l->hoursOn($wd);
            $day = [];
            for ($t = $open; $t + $l->getDuration() <= $close; $t += $step) {
                $s = $d->setTime(0, $t);
                $e = $d->setTime(0, $t + $l->getDuration());
                if ($s >= $now && !self::hits($busy, $s, $e, $l->getBlocker())) {
                    $day[] = self::hm($t);
                }
            }
            if ($day) {
                $out[$ymd] = $day;
            }
        }

        return $out;
    }

    /**
     * Cached briefly for the public page; any change to the calendar or the link triggers a new calculation at once.
     *
     * @return array<string, list<string>>
     */
    public function offered(BookingLink $l): array
    {
        $now = $this->changes->current();
        $key = hash('sha256', serialize([$l->getId(), $now['calendar'], $now['tasks'], Clock::today()->format('Y-m-d'), $l->getDuration(), $l->getBlocker(), $l->getLead(), $l->getMaxPerDay(), $l->getWeekdays(), $l->getHours(), $l->getKinds()]));

        $slots = $this->cache->get('slots.'.$key, function (ItemInterface $i) use ($l): array {
            $i->expiresAfter(600);

            return $this->slots($l);
        });
        // The cache may be from earlier today, so drop times that have passed
        $today = Clock::today()->format('Y-m-d');
        $slots[$today] = array_values(array_filter($slots[$today] ?? [], static fn (string $t) => $t >= Clock::now()->format('H:i')));

        return array_filter($slots);
    }

    /** @return list<string> kinds on this day: no "place" when working from home */
    public function kinds(BookingLink $l, \DateTimeImmutable $day): array
    {
        return self::kindsAt($l, $this->presence->places([$l->getOwner()], $day, $day->modify('+1 day'))[$l->getOwner()->getId().'|'.$day->format('Y-m-d')] ?? null);
    }

    /** @return list<string> */
    private static function kindsAt(BookingLink $l, ?string $place): array
    {
        return 'home' === $place ? array_values(array_diff($l->getKinds(), ['place'])) : $l->getKinds();
    }

    /**
     * Between two entries the longer blocker counts, they do not add up.
     *
     * @param list<array{\DateTimeImmutable, \DateTimeImmutable, int}> $busy
     */
    private static function hits(array $busy, \DateTimeImmutable $s, \DateTimeImmutable $e, int $blocker): bool
    {
        foreach ($busy as [$x, $y, $b]) {
            $gap = max($b, $blocker);
            if ($x < $e->modify("+$gap minutes") && $y > $s->modify("-$gap minutes")) {
                return true;
            }
        }

        return false;
    }

    public function isBusy(Member $m, \DateTimeImmutable $s, \DateTimeImmutable $e, int $skip = 0): bool
    {
        return self::hits($this->busy($m, $s->setTime(0, 0), $s->setTime(0, 0)->modify('+1 day'), $skip), $s, $e, 0);
    }

    /**
     * Without cancelled bookings.
     *
     * @return array<string, int>
     */
    public function bookedPerDay(BookingLink $l, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach ($this->bookings($l, $from, $to) as $e) {
            $k = $e->getStartsAt()->format('Y-m-d');
            $out[$k] = ($out[$k] ?? 0) + 1;
        }

        return $out;
    }

    /** @return list<Event> without cancelled ones */
    public function bookings(BookingLink $l, \DateTimeImmutable $from, ?\DateTimeImmutable $to = null): array
    {
        $q = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')
            ->where('e.bookingLink = :l AND e.cancelledAt IS NULL AND e.endsAt >= :from')->setParameter('l', $l)->setParameter('from', $from)
            ->orderBy('e.startsAt', 'ASC');
        if (null !== $to) {
            $q->andWhere('e.startsAt < :to')->setParameter('to', $to);
        }

        return $q->getQuery()->getResult();
    }

    /**
     * Holidays and whole days away are not included.
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable, int}> start, end, blocker
     */
    public function busy(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to, int $skip = 0): array
    {
        $out = [];
        $state = Workdays::state($this->em);
        foreach ($this->view->events([$m], $from, $to) as [$e, $people]) {
            if (null !== $e->getCancelledAt() || $e->getId() === $skip) {
                continue;
            }
            foreach (Recurrence::occurrences($e, $from, $to, $state) as [$s, $end]) {
                if ($e->getOwner() === $m) {
                    $out[] = [$s, $end, $e->getBlocker()];
                } elseif (!$people[$m->getId()]->isOut($s)) {
                    $out[] = [$s, $end, 0];
                }
            }
        }
        foreach ($this->view->subscribed($m, $from, $to) as $se) {
            if ($se->getSubscription()->isBlocking() && !$se->isAllDay()) {
                $out[] = [$se->getStartsAt(), $se->getEndsAt(), 0];
            }
        }
        foreach ($this->absences->active([$m], $from, $to) as $a) {
            $out[] = [$a->getDay()->setTime(0, $a->getStart()), $a->getDay()->setTime(0, $a->getEnd()), 0];
        }
        // Scheduled means committed: such tasks block their time
        foreach ($this->planning->items($m, $from->setTime(0, 0), $to) as $i) {
            if (!$i['missed']) {
                $out[] = [$i['day']->setTime(0, $i['start']), $i['day']->setTime(0, $i['start'] + $i['minutes']), 0];
            }
        }

        return $out;
    }

    /**
     * @param array{first: string, last: string, email: string, phone: string, message: string, kind: string} $who
     *
     * @param string $lang language of the booking, also used for mails to the customer
     *
     * @return string|array{Event, bool} message key of the error, or the event and whether the confirmation was sent
     */
    public function book(BookingLink $l, string $day, string $time, array $who, string $baseUrl, string $lang = 'de'): string|array
    {
        // One booking at a time per person: lock first, then check again, so no time is ever given away twice
        $res = $this->em->wrapInTransaction(function () use ($l, $day, $time, $who, $lang): string|array {
            $this->em->find(Member::class, $l->getOwner()->getId(), LockMode::PESSIMISTIC_WRITE);
            if (!\in_array($time, $this->slots($l)[$day] ?? [], true)) {
                return 'booking.taken';
            }
            if (!\in_array($who['kind'], $this->kinds($l, new \DateTimeImmutable($day)), true)) {
                return 'booking.pick_kind';
            }
            if (null !== $stop = $this->limits->book($l, $who['email'])) {
                return $stop;
            }

            return $this->store($l, new \DateTimeImmutable($day.' '.$time), $who, $lang);
        });
        if (\is_string($res)) {
            return $res;
        }
        [$ev, $guest] = $res;
        $name = $guest->getName();

        // Failing to send the confirmation or the notice to the owner does not undo the booking
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $intro = '<p>'.$this->t->trans('guest_mail.hello', ['%name%' => $e($name)], null, $lang).'</p><p>'.$this->t->trans('guest_mail.booked', ['%host%' => $e($l->getOwner()->getName())], null, $lang).'</p>'
            .'<p><b>'.$e($l->getTitle()).'</b><br>'.$e($this->invites->when($ev, $lang)).'</p>'
            .$this->howHtml($l, $who['kind'], $who['phone'], $lang);
        $sent = $this->invites->confirmBooking($ev, $guest, $intro, $baseUrl);
        $this->invites->notifyOwner($ev, 'guest_mail.subject_new', 'guest_mail.was_booked', $name, $baseUrl);

        return [$ev, $sent];
    }

    /**
     * @param array{first: string, last: string, email: string, phone: string, message: string, kind: string} $who
     *
     * @return array{Event, EventGuest}
     */
    private function store(BookingLink $l, \DateTimeImmutable $start, array $who, string $lang): array
    {
        // The event belongs to the owner, so it is in their language
        $say = fn (string $k, array $p = []) => $this->t->trans('booking.'.$k, $p, null, $l->getOwner()->getLanguage());
        $name = trim($who['first'].' '.$who['last']);
        $phone = 'phone' === $who['kind'];
        $ev = new Event($l->getOwner(), $say('event_title', ['%topic%' => $l->getTitle(), '%name%' => $name]), $start, $start->modify('+'.$l->getDuration().' minutes'));
        $ev->setBlocker($l->getBlocker());
        $ev->setHostNews(['kind' => 'booked']);
        $ev->setLocation(match ($who['kind']) {
            'phone' => $say('event_phone', ['%phone%' => $who['phone']]),
            'place' => $l->getAddress(),
            default => $l->getVideoUrl() ?: $say('event_video'),
        });
        $note = array_filter([
            // For a call back the number is already the place
            '' !== $who['phone'] && !$phone ? $say('note_phone', ['%phone%' => $who['phone']]) : '',
            $say('note_email', ['%email%' => $who['email']]),
            '' !== $who['message'] ? $say('note_message')."\n".$who['message'] : '',
            $say('note_via'),
        ]);
        $ev->setNote(implode("\n\n", $note));
        $ev->setReminder(15);
        $ev->setBookingLink($l);
        $this->em->persist($ev);
        $guest = new EventGuest($ev, mb_strtolower(trim($who['email'])), $name, bin2hex(random_bytes(16)));
        $guest->respond('yes');
        $guest->setLanguage($lang);
        $this->em->persist($guest);
        $this->push->event($ev->getOwner(), 'booking', 'booked', $ev);
        $this->em->flush();

        return [$ev, $guest];
    }

    public function howHtml(BookingLink $l, string $kind, string $phone, string $lang): string
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $say = fn (string $k, array $p = []) => '<p>'.$this->t->trans('booking.'.$k, $p, null, $lang).'</p>';
        $video = $e($l->getVideoUrl());

        return match (true) {
            'phone' === $kind => $say('how_phone', ['%name%' => $e($l->getOwner()->getFirstName()), '%phone%' => '<b>'.$e($phone).'</b>']),
            'place' === $kind => $say('how_place', ['%place%' => '<b>'.nl2br($e($l->getAddress())).'</b>']),
            '' !== $video => $say('how_video', ['%link%' => '<a href="'.$video.'">'.$video.'</a>']),
            default => $say('how_video_later'),
        };
    }
}
