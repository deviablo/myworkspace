<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\Member;
use App\Push\PushQueue;
use App\Tasks\Clock;
use App\Tasks\Origin;
use Doctrine\ORM\EntityManagerInterface;

/** Changes to a series split the event, so the past stays unchanged. */
final class Events
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites, private readonly Origin $origin, private readonly PushQueue $push) {}

    /**
     * @param array<string, mixed> $b day, start and minutes (start in minutes from midnight), title; everything else is optional
     *
     * @return array{Event, ?string} event and a warning if invitations were not sent
     */
    public function create(Member $me, array $b, string $baseUrl): array
    {
        [$s, $e] = self::times($b);
        $ev = new Event($me, self::text($b['title'] ?? ''), $s, $e);
        $this->apply($ev, $b);
        $this->origin->set($ev, $b, $me);
        $this->em->persist($ev);
        $this->attendees($ev, $b['with'] ?? []);
        $this->em->flush();

        return [$ev, $this->guests($ev, $b, false, false, $baseUrl)];
    }

    /**
     * @param array<string, mixed> $b as for create(); for a series also occ (day) and scope: one or following
     *
     * @return array{Event, ?string}
     */
    public function change(Event $ev, array $b, string $baseUrl): array
    {
        $series = $ev;
        if ('' !== $ev->getRepeat()) {
            [$occ, $one] = $this->scope($ev, $b['scope'] ?? '', $b['occ'] ?? '');
            if ($one) {
                unset($b['repeat'], $b['until'], $b['days']);
            }
            // Try it on a copy first, so the series stays intact if something is not allowed
            $this->fill($ev->split($occ, !$one), $b);
            $ev = $this->split($ev, $occ, $one);
        } else {
            $this->fill(clone $ev, $b);
        }
        $state = static fn (Event $e) => [$e->getStartsAt(), $e->getEndsAt(), $e->getRepeat(), $e->getRepeatUntil()?->format('Y-m-d'), $e->getWeekdays()];
        $old = $state($ev);
        $was = [$ev->getTitle(), $ev->getLocation()];
        $this->fill($ev, $b);
        if (\array_key_exists('with', $b)) {
            $this->attendees($ev, $b['with']);
        }
        $moved = $old != $state($ev);
        $news = array_keys(array_filter([
            'date' => $old[0]->format('Y-m-d') !== $ev->getStartsAt()->format('Y-m-d') || $old[2] !== $ev->getRepeat() || $old[4] !== $ev->getWeekdays(),
            'time' => $old[0]->format('H:i') !== $ev->getStartsAt()->format('H:i') || $old[1]->format('H:i') !== $ev->getEndsAt()->format('H:i'),
            'title' => $was[0] !== $ev->getTitle(),
            'place' => $was[1] !== $ev->getLocation(),
        ]));
        $this->em->flush();
        $this->tell($ev, $news, $moved);
        $ev->touch();
        $this->em->flush();
        // Guests get the shortened series again, their reply is kept
        $warning = $series !== $ev && !$this->dropEmpty($series, $baseUrl) && $this->invites->guests($series) ? $this->invites->sync($series, null, true, false, $baseUrl) : null;

        return [$ev, $this->guests($ev, $b, $moved || [] !== $news || $series !== $ev, $moved, $baseUrl) ?? $warning];
    }

    public function delete(Event $ev, string $scope, string $occ, string $baseUrl): void
    {
        if ('' === $ev->getRepeat()) {
            $this->invites->cancelAll($ev, $baseUrl);
            if ($this->people($ev) && $ev->getEndsAt() >= Clock::today()) {
                $ev->cancel();
                $this->called($ev, $this->people($ev));
            } else {
                $this->em->remove($ev);
            }
            $this->em->flush();

            return;
        }
        [$day, $one] = $this->scope($ev, $scope, $occ);
        if ($this->people($ev) && $day >= Clock::today()) {
            $mark = $ev->split($day, false);
            $mark->cancel();
            $this->em->persist($mark);
            $this->copyPeople($ev, $mark);
            $this->called($mark, $this->people($ev));
        }
        if ($one) {
            $ev->addExdate($day->format('Y-m-d'));
        } elseif ($day <= $ev->getStartsAt()) {
            $this->invites->cancelAll($ev, $baseUrl);
            $this->em->remove($ev);
            $this->em->flush();

            return;
        } else {
            $ev->setRepeatUntil($day->modify('-1 day'));
        }
        $this->em->flush();
        if (!$this->dropEmpty($ev, $baseUrl) && $this->invites->guests($ev)) {
            $this->invites->sync($ev, null, true, false, $baseUrl, $one ? $day : null);
        }
    }

    /**
     * The organiser of a private event leaves the workspace. Invited people still see it as cancelled; for that it has to belong to
     * someone who already knew about it.
     */
    public function abandon(Event $ev, string $baseUrl): void
    {
        $this->invites->cancelAll($ev, $baseUrl);
        $days = [];
        foreach (Recurrence::occurrences($ev, Clock::today(), Clock::today()->modify('+1 year'), Workdays::state($this->em)) as [$start, $end]) {
            foreach ($end > Clock::now() ? $this->people($ev) : [] as $a) {
                if (!$a->isOut($start) && !\in_array($a, array_merge(...array_values($days)), true)) {
                    $days[$start->format('Y-m-d')][] = $a;
                }
            }
        }
        if ('' === $ev->getRepeat() && $days) {
            $ev->cancel();
            $this->called($ev, array_values($days)[0]);
            $ev->setOwner(array_values($days)[0][0]->getMember());
        } else {
            foreach ($days as $day => $people) {
                $mark = $ev->split(new \DateTimeImmutable($day), false);
                $mark->cancel();
                $mark->setOwner($people[0]->getMember());
                $this->em->persist($mark);
                foreach ($people as $a) {
                    $this->em->persist($a->copyTo($mark));
                }
                $this->called($mark, $people);
            }
            foreach ([...$this->people($ev), ...$this->invites->guests($ev), $ev] as $x) {
                $this->em->remove($x);
            }
        }
        $this->em->flush();
    }

    private function dropEmpty(Event $ev, string $baseUrl): bool
    {
        if (!Recurrence::isEmpty($ev, Workdays::state($this->em))) {
            return false;
        }
        $this->invites->cancelAll($ev, $baseUrl);
        $this->em->remove($ev);
        $this->em->flush();

        return true;
    }

    public function decline(EventAttendee $a, string $scope, string $occ, bool $back): void
    {
        $ev = $a->getEvent();
        [$day, $one] = '' === $ev->getRepeat() ? [$ev->getStartsAt()->setTime(0, 0), false] : $this->scope($ev, $scope, $occ);
        $back ? $a->rejoin($day) : $a->decline($day, !$one);
        $a->see();
        if (!$back) {
            $this->push->event($ev->getOwner(), 'booking', 'declined', $ev, ['who' => $a->getMember()->getFirstName(), 'by' => $a->getMember()->getId(), 'day' => $day->format('Y-m-d')]);
        }
        $ev->setHostNews($back ? null : ['kind' => 'declined', 'who' => $a->getMember()->getFirstName(), 'day' => $day->format('Y-m-d'), 'series' => '' === $ev->getRepeat() ? '' : ($one ? 'one' : 'following')]);
        $this->em->flush();
    }


    /** @return array{\DateTimeImmutable, bool} day of the occurrence and whether only this one is meant */
    private function scope(Event $ev, mixed $scope, mixed $occ): array
    {
        if ('one' !== $scope && 'following' !== $scope) {
            throw new \InvalidArgumentException('event.which');
        }
        $day = self::day($occ);
        if (!Recurrence::on($ev, $day, Workdays::state($this->em))) {
            throw new \InvalidArgumentException('event.gone');
        }

        return [$day, 'one' === $scope];
    }

    /** From the first day of the series there is nothing to split. */
    private function split(Event $ev, \DateTimeImmutable $day, bool $one): Event
    {
        if (!$one && $day->format('Y-m-d') === $ev->getStartsAt()->format('Y-m-d')) {
            return $ev;
        }
        $x = $ev->split($day, !$one);
        $one ? $ev->addExdate($day->format('Y-m-d')) : $ev->setRepeatUntil($day->modify('-1 day'));
        $this->em->persist($x);
        $this->copyPeople($ev, $x);
        foreach ($this->invites->guests($ev) as $g) {
            $this->em->persist($g->copyTo($x));
        }
        $this->em->flush();

        return $x;
    }

    private function copyPeople(Event $from, Event $to): void
    {
        foreach ($this->people($from) as $a) {
            if (!$a->isOut($to->getStartsAt()) || '' !== $to->getRepeat() || null === $to->getCancelledAt()) {
                $this->em->persist($a->copyTo($to));
            }
        }
    }

    /**
     * @param list<EventAttendee> $people
     */
    private function called(Event $ev, array $people): void
    {
        foreach ($people as $a) {
            if (!$a->isOut($ev->getStartsAt()) && !$a->isDismissed()) {
                $this->push->event($a->getMember(), 'invite', 'cancelled', $ev);
            }
        }
    }

    /** @return list<EventAttendee> */
    private function people(Event $ev): array
    {
        return $this->em->getRepository(EventAttendee::class)->findBy(['event' => $ev]);
    }

    /**
     * A new time voids their declines.
     *
     * @param list<string> $news
     */
    private function tell(Event $ev, array $news, bool $moved): void
    {
        $people = $this->people($ev);
        if (!$news && !$moved || !$people) {
            return;
        }
        foreach ($people as $a) {
            $a->tell($news ?: ['date']);
            $this->push->event($a->getMember(), 'invite', 'changed', $ev, ['news' => $news ?: ['date']]);
            if ($moved) {
                $a->reset();
            }
        }
    }

    /** @param array<string, mixed> $b */
    private function fill(Event $ev, array $b): void
    {
        if (isset($b['day']) || isset($b['start']) || isset($b['minutes'])) {
            $ev->setTimes(...self::times($b + ['day' => $ev->getStartsAt()->format('Y-m-d'), 'start' => $ev->getStart(), 'minutes' => $ev->getMinutes()]));
        }
        if (isset($b['title'])) {
            $ev->setTitle(self::text($b['title']));
        }
        $this->apply($ev, $b);
    }

    /** @param array<string, mixed> $b */
    private function apply(Event $ev, array $b): void
    {
        if (isset($b['repeat'])) {
            $ev->setRepeat(self::text($b['repeat']));
        }
        if (isset($b['days'])) {
            $ev->setWeekdays(Weekdays::clean($b['days']));
        }
        if (\array_key_exists('until', $b)) {
            $until = '' === $ev->getRepeat() || null === $b['until'] || '' === $b['until'] ? null : self::day($b['until']);
            if (null !== $until && $until < $ev->getStartsAt()->setTime(0, 0)) {
                throw new \InvalidArgumentException('event.until_first');
            }
            $ev->setRepeatUntil($until);
        }
        if (isset($b['location'])) {
            $ev->setLocation(self::text($b['location']));
        }
        if (isset($b['note'])) {
            $ev->setNote(self::text($b['note']));
        }
        if (isset($b['private'])) {
            $ev->setPrivate((bool) $b['private']);
        }
        if (\array_key_exists('reminder', $b)) {
            $ev->setReminder(null === $b['reminder'] ? null : (int) $b['reminder']);
        }
        if (isset($b['blocker'])) {
            $ev->setBlocker((int) $b['blocker']);
        }
        if ('' !== $ev->getRepeat()) {
            $first = Recurrence::first($ev, Workdays::state($this->em)) ?? throw new \InvalidArgumentException('event.only_private');
            if ($first != $ev->getStartsAt()) {
                $ev->startOn($first);
            }
        }
    }

    private function attendees(Event $ev, mixed $ids): void
    {
        $want = \is_array($ids) ? array_map('intval', $ids) : [];
        $have = [];
        foreach (null === $ev->getId() ? [] : $this->people($ev) as $a) {
            if (\in_array($a->getMember()->getId(), $want, true)) {
                $have[] = $a->getMember()->getId();
            } else {
                $this->em->remove($a);
            }
        }
        foreach (array_unique(array_diff($want, $have, [$ev->getOwner()->getId()])) as $id) {
            $m = $this->em->find(Member::class, $id);
            if ($m instanceof Member) {
                $this->em->persist(new EventAttendee($ev, $m));
                $this->push->event($m, 'invite', 'invited', $ev, ['who' => $ev->getOwner()->getFirstName()]);
            }
        }
    }

    /**
     * @param array<string, mixed> $b
     */
    private function guests(Event $ev, array $b, bool $changed, bool $moved, string $baseUrl): ?string
    {
        $wanted = isset($b['guests']) && \is_array($b['guests'])
            ? array_values(array_map(static fn ($g) => \is_array($g) ? ['email' => self::text($g['email'] ?? ''), 'name' => self::text($g['name'] ?? '')] : ['email' => self::text($g)], $b['guests']))
            : null;

        return $this->invites->sync($ev, $wanted, $changed, $moved, $baseUrl);
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private static function times(array $b): array
    {
        $day = self::day($b['day'] ?? '');
        $start = (int) ($b['start'] ?? -1);
        $minutes = (int) ($b['minutes'] ?? 0);
        if ($start < 0 || $minutes < 5 || $start + $minutes > 1440) {
            throw new \InvalidArgumentException('event.same_day');
        }

        return [$day->setTime(0, $start), $day->setTime(0, $start + $minutes)];
    }

    private static function day(mixed $v): \DateTimeImmutable
    {
        return Clock::day($v) ?? throw new \InvalidArgumentException('api.bad_day');
    }

    private static function text(mixed $v): string { return \is_scalar($v) ? (string) $v : ''; }
}
