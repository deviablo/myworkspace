<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Contacts\ContactService;
use App\Entity\Absence;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\Member;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;
use App\Tasks\Clock;
use App\Tasks\Origin;
use App\Tasks\TaskView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Calendar data for one person, filtered here on the server: private entries, blockers and blocking subscriptions of others are just
 * busy, without a title. Booked events omit the place, as it often holds the customer's phone number. Only participants see note and
 * guests. Times are always day, start and duration in minutes.
 */
final class CalendarView
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ContactService $contacts, private readonly TaskView $tasks, private readonly PresenceHistory $history, private readonly Absences $absences, private readonly Origin $origin, private readonly TranslatorInterface $t) {}

    /**
     * @param list<int> $with colleagues whose calendars are shown as well
     *
     * @return array<string, mixed>
     */
    public function build(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to, array $with = []): array
    {
        $members = $this->em->getRepository(Member::class)->findBy([], ['id' => 'ASC']);
        $shown = array_values(array_filter($members, static fn (Member $m) => $m !== $me && \in_array($m->getId(), $with, true)));
        $feeds = $this->feeds($me, $from, $to);

        return [
            'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
            'members' => array_map(static fn (Member $m) => ['id' => $m->getId(), 'name' => $m->getName(), 'first' => $m->getFirstName(), 'color' => $m->getColor(), 'avatar' => $m->getAvatar()], $members),
            'events' => $this->mine($me, $from, $to),
            'slots' => $this->tasks->calendar($me, $me, $from, $to),
            'others' => array_merge(...array_map(fn (Member $m) => $this->others($m, $me, $from, $to), $shown), ...array_map(fn (Member $m) => $this->tasks->calendar($me, $m, $from, $to), $shown)),
            'holidays' => $this->holidays($from, $to),
            'birthdays' => $this->contacts->birthdays($me, $from, $to),
            'feed' => $feeds['timed'], 'feedDays' => $feeds['days'],
            'presence' => $this->presence($me, $members, $from, $to),
            'absences' => array_map(static fn (Absence $a) => ['id' => $a->getId(), 'day' => $a->getDay()->format('Y-m-d'), 'start' => $a->getStart(), 'minutes' => $a->getMinutes(), 'kind' => $a->getKind()], $this->absences->of([$me], $from, $to)),
            'subscriptions' => array_map(fn (Subscription $x) => ['error' => null === $x->getError() ? null : $this->t->trans($x->getError())] + $x->json(), $this->em->getRepository(Subscription::class)->findBy(['member' => $me], ['id' => 'ASC'])),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $events = $this->events([$me], $from, $to);
        $guests = [];
        foreach ($events ? $this->em->getRepository(EventGuest::class)->findBy(['event' => array_column($events, 0)], ['id' => 'ASC']) : [] as $g) {
            $guests[$g->getEvent()->getId()][] = ['email' => $g->getEmail(), 'name' => $g->getName(), 'status' => $g->getStatus()];
        }
        $out = [];
        $state = Workdays::state($this->em);
        foreach ($events as [$e, $people]) {
            $mine = $people[$me->getId()] ?? null;
            // Cancelled because someone left the workspace: one of the invited people owns the event only as a formality
            $orphan = null !== $e->getCancelledAt() && isset($people[$e->getOwner()->getId()]);
            $host = $e->getOwner() === $me && !$orphan;
            if (null !== $e->getCancelledAt() && ($host || null === $mine || $mine->isDismissed() || $e->getEndsAt() < Clock::today())) {
                continue;
            }
            foreach (Recurrence::occurrences($e, $from, $to, $state) as [$s]) {
                if (!$host && $mine?->isOut($s)) {
                    continue;
                }
                $out[] = [
                    'id' => $e->getId(), 'day' => $s->format('Y-m-d'), 'start' => $e->getStart(), 'minutes' => $e->getMinutes(),
                    'title' => $e->getTitle(), 'location' => $e->getLocation(), 'note' => $e->getNote(), 'private' => $e->isPrivate(),
                    'repeat' => $e->getRepeat(), 'days' => $e->getWeekdays(), 'until' => $e->getRepeatUntil()?->format('Y-m-d'),
                    'owner' => $orphan ? null : $e->getOwner()->getId(), 'host' => $host, 'cancelled' => null !== $e->getCancelledAt(),
                    'with' => array_map(static fn (EventAttendee $a) => ['id' => $a->getMember()->getId(), 'out' => $a->isOut($s)], array_values($people)),
                    'guests' => $guests[$e->getId()] ?? [],
                    'origin' => $this->origin->json($e, $me),
                    'news' => $host ? $e->getHostNews() : ($mine?->getNews() ? ['kind' => ['invited'] === $mine->getNews() ? 'invited' : 'changed', 'what' => $mine->getNews()] : null),
                ] + ($host ? ['reminder' => $e->getReminder(), 'blocker' => $e->getBlocker()] : ['reminder' => $e->getReminder(), 'blocker' => 0]);
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function others(Member $of, Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        $state = Workdays::state($this->em);
        $add = static function (string $day, int $start, int $minutes, ?Event $e) use (&$out, $of): void {
            $out[] = ['who' => $of->getId(), 'day' => $day, 'start' => $start, 'minutes' => $minutes, 'title' => $e?->getTitle(), 'busy' => null === $e] + (null !== $e && '' !== $e->getLocation() && !$e->isBooked() ? ['location' => $e->getLocation()] : []);
        };
        foreach ($this->events([$of], $from, $to) as [$e, $people]) {
            if (null !== $e->getCancelledAt()) {
                continue;
            }
            // Participants always see the title; otherwise both sides must allow it
            $in = $e->getOwner() === $me || isset($people[$me->getId()]);
            $open = $in || (!$e->isPrivate() && $of->isShowDetails() && $e->getOwner()->isShowDetails());
            foreach (Recurrence::occurrences($e, $from, $to, $state) as [$s]) {
                if ($e->getOwner() !== $of && $people[$of->getId()]->isOut($s)) {
                    continue;
                }
                $day = $s->format('Y-m-d');
                $end = $e->getStart() + $e->getMinutes();
                $add($day, $e->getStart(), $e->getMinutes(), $open ? $e : null);
                if ($e->getOwner() === $of && $e->getBlocker() > 0) {
                    $before = min($e->getBlocker(), $e->getStart());
                    $after = min($e->getBlocker(), 1440 - $end);
                    $before > 0 && $add($day, $e->getStart() - $before, $before, null);
                    $after > 0 && $add($day, $end, $after, null);
                }
            }
        }
        foreach ($this->subscribed($of, $from, $to) as $se) {
            if ($se->getSubscription()->isBlocking() && !$se->isAllDay()) {
                foreach (self::pieces($se->getStartsAt(), $se->getEndsAt(), $from, $to) as [$day, $start, $minutes]) {
                    $add($day, $start, $minutes, null);
                }
            }
        }
        foreach ($this->absences->active([$of], $from, $to) as $a) {
            $out[] = ['who' => $of->getId(), 'day' => $a->getDay()->format('Y-m-d'), 'start' => $a->getStart(), 'minutes' => $a->getMinutes(), 'title' => null, 'busy' => true, 'away' => true];
        }

        return $out;
    }

    /**
     * @param list<Member> $who
     *
     * @return list<array{Event, array<int, EventAttendee>}> with the invited people by member ID
     */
    public function events(array $who, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<Event> $rows */
        $rows = $this->em->createQuery('SELECT e, o FROM '.Event::class.' e JOIN e.owner o WHERE e.startsAt < :to AND ((e.recurrence = \'\' AND e.endsAt > :from) OR (e.recurrence <> \'\' AND (e.repeatUntil IS NULL OR e.repeatUntil >= :day)))'
            .' AND (e.owner IN (:who) OR EXISTS(SELECT 1 FROM '.EventAttendee::class.' a WHERE a.event = e AND a.member IN (:who))) ORDER BY e.startsAt, e.id')
            ->setParameters(['from' => $from, 'to' => $to, 'day' => $from->setTime(0, 0), 'who' => $who])->getResult();
        $people = [];
        foreach ($rows ? $this->em->getRepository(EventAttendee::class)->findBy(['event' => $rows], ['id' => 'ASC']) : [] as $a) {
            $people[(int) $a->getEvent()->getId()][(int) $a->getMember()->getId()] = $a;
        }

        return array_map(static fn (Event $e) => [$e, $people[(int) $e->getId()] ?? []], $rows);
    }

    /**
     * @return list<SubscriptionEvent>
     */
    public function subscribed(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->em->createQuery('SELECT e, s FROM '.SubscriptionEvent::class.' e JOIN e.subscription s WHERE s.member = :m AND s.shown = true AND e.startsAt < :to AND e.endsAt >= :from ORDER BY e.startsAt, e.id')
            ->setParameters(['m' => $m, 'from' => $from, 'to' => $to])->getResult();
    }

    /**
     * @return list<array{string, int, int}> day, start, duration
     */
    public static function pieces(\DateTimeImmutable $s, \DateTimeImmutable $e, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $min = static fn (\DateTimeImmutable $d) => (int) $d->format('G') * 60 + (int) $d->format('i');
        $out = [];
        for ($d = max($s, $from)->setTime(0, 0); $d < $to && $d <= $e; $d = $d->modify('+1 day')) {
            $a = $d < $s ? $min($s) : 0;
            $b = $d->modify('+1 day') <= $e ? 1440 : $min($e);
            // Entries without a duration must still be visible
            if ($b > $a || $s == $e) {
                $out[] = [$d->format('Y-m-d'), $a, max(15, $b - $a)];
            }
        }

        return $out;
    }

    /** @return array{timed: list<array<string, mixed>>, days: array<string, list<array<string, mixed>>>} */
    private function feeds(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $timed = [];
        $days = [];
        foreach ($this->subscribed($me, $from, $to) as $se) {
            $x = ['title' => $se->getTitle() ?: $this->t->trans('subscription.untitled'), 'sub' => $se->getSubscription()->getId()];
            if ($se->isAllDay()) {
                for ($d = max($se->getStartsAt(), $from); $d <= $se->getEndsAt() && $d < $to; $d = $d->modify('+1 day')) {
                    $days[$d->format('Y-m-d')][] = $x;
                }
                continue;
            }
            foreach (self::pieces($se->getStartsAt(), $se->getEndsAt(), $from, $to) as [$day, $start, $minutes]) {
                $timed[] = $x + ['id' => $se->getId(), 'day' => $day, 'start' => $start, 'minutes' => $minutes, 'location' => $se->getLocation()];
            }
        }

        return ['timed' => $timed, 'days' => $days];
    }

    /** @return array<string, string> */
    private function holidays(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $state = Workdays::state($this->em);
        $out = [];
        for ($y = (int) $from->format('Y'); $y <= (int) $to->format('Y'); ++$y) {
            foreach (Holidays::forYear($y, $state) as $d => $name) {
                if ($d >= $from->format('Y-m-d') && $d < $to->format('Y-m-d')) {
                    $out[$d] = $name;
                }
            }
        }

        return $out;
    }

    /**
     * Start and minutes are set only for people who are away or at home for part of the day.
     *
     * @param list<Member> $members
     *
     * @return array<string, array{me: string|null, can: list<string>, people: list<array<string, mixed>>}>
     */
    private function presence(Member $me, array $members, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $places = $this->history->places($members, $from, $to);
        $hours = [];
        foreach ($this->absences->home(array_values(array_filter($members, static fn (Member $m) => $m !== $me)), $from, $to) as $a) {
            $hours[$a->getDay()->format('Y-m-d')][] = ['id' => $a->getMember()->getId(), 'place' => 'home', 'start' => $a->getStart(), 'minutes' => $a->getMinutes()];
        }
        $out = [];
        for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            $people = [];
            foreach (['home', 'away'] as $place) {
                foreach ($members as $m) {
                    if ($m !== $me && ($places[$m->getId().'|'.$ymd] ?? null) === $place) {
                        $people[] = ['id' => $m->getId(), 'place' => $place];
                    }
                }
            }
            $out[$ymd] = ['me' => $places[$me->getId().'|'.$ymd] ?? null, 'can' => $this->history->canMark($me, $d) ? ['home', 'away'] : [], 'people' => [...$people, ...$hours[$ymd] ?? []]];
        }

        return $out;
    }
}
