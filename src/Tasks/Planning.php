<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Calendar\PresenceHistory;
use App\Calendar\Weekdays;
use App\Calendar\Workdays;
use App\Entity\Member;
use App\Entity\Task;
use App\Entity\TaskSlot;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Whether something was missed is calculated from the date, never switched overnight, so it is right even without a cron job.
 *
 * @phpstan-type Item array{task: Task, day: \DateTimeImmutable, start: int, minutes: int, done: bool, missed: bool, occ: \DateTimeImmutable|null}
 */
final class Planning
{
    /** Days ahead that own tasks can be scheduled */
    public const AHEAD = 14;

    public function __construct(private readonly EntityManagerInterface $em, private readonly PresenceHistory $presence) {}

    /**
     * $to is excluded.
     *
     * @return list<Item>
     */
    public function items(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $today = Clock::today();
        $out = [];
        $rows = $this->em->createQuery('SELECT s, t FROM '.TaskSlot::class.' s JOIN s.task t WHERE s.member = :m AND s.day >= :a AND s.day < :b')
            ->setParameters(['m' => $m, 'a' => $from, 'b' => $to])->getResult();
        foreach ($rows as $s) {
            /** @var TaskSlot $s */
            $day = $s->getDay();
            if (null === $day) {
                continue;
            }
            $t = $s->getTask();
            // Done applies to the last slot; earlier ones remain missed
            $done = null !== $s->getOcc() ? $s->isDone() : (null !== $t->getDoneAt() && $day >= $t->getDoneAt()->setTime(0, 0));
            $out[] = ['task' => $t, 'day' => $day, 'start' => $s->getStart(), 'minutes' => $s->getMinutes(), 'done' => $done, 'missed' => !$done && $day < $today, 'occ' => $s->getOcc()];
        }
        $state = $this->state();
        foreach ($this->routines($m) as $t) {
            $own = $this->exceptions($t);
            foreach ($this->days($t, $from, $to, $state) as $day) {
                if (!isset($own[$day->format('Y-m-d')])) {
                    $out[] = ['task' => $t, 'day' => $day, 'start' => $t->getRepeatStart(), 'minutes' => $t->getMinutes(), 'done' => false, 'missed' => $day < $today, 'occ' => $day];
                }
            }
        }
        usort($out, static fn ($a, $b) => [$a['day'], $a['start'], $a['task']->getId()] <=> [$b['day'], $b['start'], $b['task']->getId()]);

        return $out;
    }

    /**
     * What can still be scheduled. occ: only this one occurrence of a routine.
     *
     * @return array{sprint: list<array{task: Task, back: bool, occ: null}>, own: list<array{task: Task, back: bool, occ: \DateTimeImmutable|null}>}
     */
    public function tray(Member $m): array
    {
        $today = Clock::today();
        $slots = [];
        foreach ($this->em->createQuery('SELECT s, t FROM '.TaskSlot::class.' s JOIN s.task t WHERE s.member = :m AND s.occ IS NULL')->setParameter('m', $m)->getResult() as $s) {
            /** @var TaskSlot $s */
            $id = (int) $s->getTask()->getId();
            $slots[$id] = max($slots[$id] ?? $today->modify('-100 years'), $s->getDay() ?? $today);
        }
        $sprint = [];
        $own = [];
        foreach ($this->em->getRepository(Task::class)->findBy(['assignee' => $m], ['position' => 'ASC', 'id' => 'ASC']) as $t) {
            $last = $slots[(int) $t->getId()] ?? null;
            if ($t->isRoutine()) {
                if (null === $t->getRepeatFrom()) {
                    $own[] = ['task' => $t, 'back' => false, 'occ' => null];
                } elseif (null === $t->getRepeatUntil() && null !== ($loose = $this->loose($t))) {
                    $own[] = ['task' => $t, 'back' => $loose < $today, 'occ' => $loose];
                }
                continue;
            }
            if (null !== $last && $last >= $today) {
                continue;
            }
            if ($t->isDone()) {
                // Checked off in the tray: crossed out until the end of the day
                if (!$t->isTeam() && $t->getDoneAt() >= $today) {
                    $own[] = ['task' => $t, 'back' => null !== $last, 'occ' => null];
                }
                continue;
            }
            if (!$t->isTeam()) {
                $own[] = ['task' => $t, 'back' => null !== $last, 'occ' => null];
            } elseif ($t->getSprint()?->isRunning()) {
                $sprint[] = ['task' => $t, 'back' => null !== $last, 'occ' => null];
            }
        }

        return ['sprint' => $sprint, 'own' => $own];
    }

    /** For a routine that is not scheduled yet, the slot applies to all repetitions */
    public function place(Task $t, Member $me, \DateTimeImmutable $day, int $start, ?int $minutes = null, ?\DateTimeImmutable $occ = null): void
    {
        $this->mine($t, $me);
        $day = $day->setTime(0, 0);
        $minutes ??= $t->getMinutes();
        if (!\in_array($minutes, Task::DURATIONS, true) || $start < 0 || $start >= 1440 || 0 !== $start % 15) {
            throw new NotAllowed('task.bad_time');
        }
        if ($t->isDone()) {
            throw new NotAllowed('task.done');
        }
        $this->allowDay($t, $day);
        if (!$t->isRoutine()) {
            $slot = $this->current($t);
            $start = $this->free($me, $day, $start, $minutes, $t, null);
            null !== $slot ? $slot->place($day, $start, $minutes) : $this->em->persist(new TaskSlot($t, $day, $start, $minutes));

            return;
        }
        if (null === $t->getRepeatFrom()) {
            if (!Routine::matches($t->getRepeat(), $day, $day, $this->state(), [], $me->getWorkdays(), $t->isPrivate())) {
                throw new NotAllowed('task.only_private');
            }
            $t->setMinutes($minutes);
            $t->setSeries($day, $this->free($me, $day, $start, $minutes, $t, null));

            return;
        }
        $row = $this->occurrence($t, $occ);
        if ($row->isDone()) {
            throw new NotAllowed('task.done');
        }
        $row->place($day, $this->free($me, $day, $start, $minutes, $t, $occ), $minutes);
        $this->em->persist($row);
    }

    public function unplace(Task $t, Member $me, ?\DateTimeImmutable $occ = null): void
    {
        $this->mine($t, $me);
        if ($t->isDone()) {
            throw new NotAllowed('task.done');
        }
        if (!$t->isRoutine()) {
            if (null !== ($slot = $this->current($t))) {
                $this->em->remove($slot);
            }

            return;
        }
        $row = $this->occurrence($t, $occ);
        if ($row->isDone() || ($row->getDay() ?? Clock::today()) < Clock::today()) {
            throw new NotAllowed('task.locked');
        }
        $row->place(null, $row->getStart(), $row->getMinutes());
        $this->em->persist($row);
    }

    public function check(Task $t, Member $me, bool $done, ?\DateTimeImmutable $occ = null): void
    {
        $this->mine($t, $me);
        $today = Clock::today();
        if ($t->isRoutine()) {
            if (null === $t->getRepeatFrom()) {
                throw new NotAllowed('task.plan_first');
            }
            $row = $this->occurrence($t, $occ);
            if (null === $row->getDay()) {
                throw new NotAllowed('task.plan_first');
            }
            if ($row->getDay() < $today) {
                throw new NotAllowed('task.day_over');
            }
            $row->check($done);
            $this->em->persist($row);

            return;
        }
        if ($t->isTeam()) {
            if (!$t->getSprint()?->isRunning()) {
                throw new NotAllowed('task.sprint_over');
            }
        } elseif (!$done && $t->isDone() && $t->getDoneAt() < $today) {
            throw new NotAllowed('task.day_over');
        }
        $t->check($done);
    }

    /**
     * @param list<int> $days
     */
    public function start(Task $t, Member $me, string $repeat, array $days, ?\DateTimeImmutable $day, int $start): void
    {
        $this->mine($t, $me);
        $this->checkTime($start);
        $t->setRepeat($repeat);
        $t->setWeekdays($days);
        if (null === $day) {
            for ($day = Clock::today(); $days && !\in_array(Weekdays::of($day), $days, true); $day = $day->modify('+1 day'));
        }
        $from = $this->first($t, $repeat, $days, $day->setTime(0, 0));
        $t->setSeries($from, $this->free($me, $from, $start, $t->getMinutes(), $t, null));
    }

    /**
     * The past stays as it was, the new settings apply from today.
     *
     * @param \DateTimeImmutable|null $occ  the clicked occurrence
     * @param list<int>|null           $days new weekdays; without them only that of the clicked occurrence moves
     *
     * @return Task the task that applies from now on (a new, simple one when a routine ends)
     */
    public function repeat(Task $t, Member $me, string $repeat, ?\DateTimeImmutable $occ = null, ?\DateTimeImmutable $day = null, ?int $start = null, ?array $days = null): Task
    {
        $this->mine($t, $me);
        if ($t->isTeam() || !\in_array($repeat, Task::REPEAT, true)) {
            throw new NotAllowed('task.bad_repeat');
        }
        if ($t->isDone()) {
            throw new NotAllowed('task.done');
        }
        if (!$t->isRoutine()) {
            $slot = $this->current($t);
            if ('' !== $repeat) {
                if (null !== $slot) {
                    $this->em->remove($slot);
                    // Otherwise the removed slot would be in the way of the first occurrence
                    $this->em->flush();
                }
                $start ??= $slot?->getStart();
                if (null !== $start) {
                    $this->start($t, $me, $repeat, $days ?? [], $day ?? ($days ? null : $slot?->getDay()), $start);
                } else {
                    $t->setRepeat($repeat);
                    $t->setWeekdays($days ?? []);
                }
            }

            return $t;
        }
        if (null === $t->getRepeatFrom()) {
            if ('' !== $repeat && null !== $start) {
                $this->start($t, $me, $repeat, $days ?? $t->getWeekdays(), $day, $start);
            } else {
                $t->setRepeat($repeat);
                $t->setWeekdays($days ?? $t->getWeekdays());
            }

            return $t;
        }
        if ('' === $repeat) {
            return $this->end($t, $me, $occ);
        }
        if (null !== $start) {
            $this->checkTime($start);
        }
        if (null !== $day && 'monthly' !== $repeat) {
            $this->allowDay($t, $day);
        }
        $from = $t->getRepeatFrom();
        $week = \in_array($repeat, ['weekly', 'biweekly'], true);
        $was = $t->getWeekdays() ?: [Weekdays::of($from)];
        $moved = null !== $day && null !== $occ && $day->format('Y-m-d') !== $occ->format('Y-m-d');
        if (null === $days || !$days) {
            $days = $moved && $repeat === $t->getRepeat() ? Weekdays::swap($was, Weekdays::of($occ), Weekdays::of($day)) : ($repeat === $t->getRepeat() ? $was : [Weekdays::of($day ?? $occ ?? Clock::today())]);
        }
        $other = $repeat !== $t->getRepeat() || ($moved && 'daily' !== $repeat) || ($week && $days !== $was);
        if ($other) {
            $from = $this->first($t, $repeat, $week ? $days : [], ($day ?? $occ ?? Clock::today())->setTime(0, 0));
        }
        if ($other || (null !== $start && $start !== $t->getRepeatStart())) {
            $this->keepPast($t);
            $this->dropFuture($t);
            $t->setRepeat($repeat);
            $t->setWeekdays($week ? $days : []);
            $t->setSeries($from, $start ?? $t->getRepeatStart());
        }

        return $t;
    }

    /** Removes upcoming slots; past ones stay as a faded entry */
    public function clear(Task $t): void
    {
        foreach ($this->em->getRepository(TaskSlot::class)->findBy(['task' => $t]) as $s) {
            if (null === $s->getDay() || $s->getDay() >= Clock::today()) {
                $this->em->remove($s);
            }
        }
    }

    /** Call before changing the duration of a routine, so that the past keeps its length */
    public function keepPast(Task $t): void
    {
        if (!$t->isRoutine() || null === $t->getRepeatFrom()) {
            return;
        }
        $have = $this->exceptions($t);
        $since = max($t->getRepeatFrom(), self::keepSince());
        foreach ($this->days($t, $since, Clock::today(), $this->state()) as $d) {
            if (!isset($have[$d->format('Y-m-d')])) {
                $this->em->persist(new TaskSlot($t, $d, $t->getRepeatStart(), $t->getMinutes(), $d));
            }
        }
    }

    public static function keepSince(): \DateTimeImmutable { return Clock::today()->modify('first day of january last year'); }

    public function limit(Task $t): \DateTimeImmutable
    {
        return $t->isTeam() ? ($t->getSprint()?->getEndsOn() ?? Clock::today()) : Clock::today()->modify('+'.self::AHEAD.' days');
    }

    /** Private decides which days count, so the past is kept first and the series goes on from today */
    public function setPrivate(Task $t, bool $private): void
    {
        $from = $t->getRepeatFrom();
        if ($private === $t->isPrivate() || null === $from || null !== $t->getRepeatUntil() || $from >= Clock::today()) {
            $t->setPrivate($private);

            return;
        }
        $this->keepPast($t);
        $this->em->flush();
        $t->setPrivate($private);
        for ($d = Clock::today(), $i = 0; $i < 800; $d = $d->modify('+1 day'), ++$i) {
            // A monthly series needs its own day of the month again, not the last one of a short month
            if (Routine::occursOn($t, $d, $this->state()) && ('monthly' !== $t->getRepeat() || $d->format('j') === $from->format('j'))) {
                $t->setSeries($d, $t->getRepeatStart());

                return;
            }
        }
    }

    /** Without private, a series that only falls on weekends would never be seen again */
    public function requireDays(Task $t): void
    {
        $from = $t->getRepeatFrom();
        for ($d = null === $from ? null : max($from, Clock::today()), $i = 0; null !== $d && null === $t->getRepeatUntil(); $d = $d->modify('+1 day'), ++$i) {
            if (Routine::occursOn($t, $d, $this->state())) {
                return;
            }
            if ($i > 800) {
                throw new NotAllowed('task.only_private');
            }
        }
    }

    /** Call before changing working days: past occurrences of "every day" stay as they were */
    public function newWorkdays(Member $m): void
    {
        foreach ($this->routines($m) as $t) {
            if ('daily' === $t->getRepeat() && !$t->isPrivate() && null === $t->getRepeatUntil() && $t->getRepeatFrom() < Clock::today()) {
                $this->keepPast($t);
                $t->setSeries(Clock::today(), $t->getRepeatStart());
            }
        }
    }


    private function checkTime(int $start): void
    {
        if ($start < 0 || $start >= 1440 || 0 !== $start % 15) {
            throw new NotAllowed('task.bad_time');
        }
    }

    /**
     * Every two weeks: the week of $day counts.
     *
     * @param list<int> $days
     */
    private function first(Task $t, string $repeat, array $days, \DateTimeImmutable $day): \DateTimeImmutable
    {
        $today = Clock::today();
        $work = $t->getAssignee()?->getWorkdays() ?? [];
        if ('monthly' === $repeat) {
            if ($day < $today || $day > $today->modify('+31 days')) {
                throw new NotAllowed($day < $today ? 'task.day_over' : 'task.too_far');
            }

            return Routine::matches($repeat, $day, $day, $this->state(), [], $work, $t->isPrivate()) ? $day : throw new NotAllowed('task.only_private');
        }
        for ($d = $today, $i = 0; $i < 60; $d = $d->modify('+1 day'), ++$i) {
            if (Routine::matches($repeat, $day, $d, $this->state(), $days, $work, $t->isPrivate())) {
                return $d;
            }
        }

        throw new NotAllowed('task.only_private');
    }

    private function end(Task $t, Member $me, ?\DateTimeImmutable $occ): Task
    {
        $today = Clock::today();
        $slot = null;
        $occ ??= $this->loose($t);
        if (null !== $occ) {
            $row = $this->occurrence($t, $occ);
            if (!$row->isDone() && (null === $row->getDay() || $row->getDay() >= $today || $occ < $today)) {
                $slot = $row;
            }
        }
        $next = Task::own($me, $t->getTitle(), $t->getMinutes());
        $next->setNote($t->getNote());
        $next->setPrivate($t->isPrivate());
        if (null !== $t->getOriginNote()) {
            $next->fromNote($t->getOriginNote());
        }
        if (null !== $t->getOriginAccount()) {
            $next->fromMail($t->getOriginAccount(), $t->getOriginMessage());
        }
        $this->keepPast($t);
        $this->dropFuture($t);
        $t->endSeries($today->modify('-1 day'));
        if (null !== $slot) {
            $this->em->persist($next);
            if (null !== $slot->getDay() && $slot->getDay() >= $today) {
                $this->em->persist(new TaskSlot($next, $slot->getDay(), $slot->getStart(), $slot->getMinutes()));
            }

            return $next;
        }

        return $t;
    }

    /** The one occurrence of a routine in the tray: put back, or missed and not due again yet */
    private function loose(Task $t): ?\DateTimeImmutable
    {
        $today = Clock::today();
        $rows = $this->exceptions($t);
        $found = null;
        foreach ($rows as $s) {
            $open = !$s->isDone() && (null === $s->getDay() || $s->getDay() < $today);
            if ($open && null !== $s->getOcc() && (null === $found || $s->getOcc() > $found)) {
                $found = $s->getOcc();
            }
        }
        $days = $this->days($t, max($t->getRepeatFrom() ?? $today, $today->modify('-32 days')), $today->modify('+1 day'), $this->state());
        foreach ($days as $d) {
            if (!isset($rows[$d->format('Y-m-d')]) && (null === $found || $d > $found)) {
                $found = $d < $today ? $d : null;
            }
        }
        foreach ($rows as $s) {
            if (null !== $found && $s->getOcc() > $found && $s->getOcc() <= $today) {
                return null;
            }
        }

        return $found;
    }

    /** @return list<\DateTimeImmutable> days according to the repetition; absences do not pause what is private */
    private function days(Task $t, \DateTimeImmutable $from, \DateTimeImmutable $to, string $state): array
    {
        $first = $t->getRepeatFrom();
        if (null === $first || null === $t->getAssignee()) {
            return [];
        }
        $from = max($from, $first);
        if ($from >= $to) {
            return [];
        }
        $away = $t->isPrivate() ? [] : $this->presence->away($from, $to);
        $out = [];
        for ($d = $from->setTime(0, 0); $d < $to; $d = $d->modify('+1 day')) {
            if (Routine::occursOn($t, $d, $state) && !isset($away[$t->getAssignee()->getId().'|'.$d->format('Y-m-d')])) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /** @return list<Task> */
    private function routines(Member $m): array
    {
        return $this->em->createQuery('SELECT t FROM '.Task::class.' t WHERE t.assignee = :m AND t.recurrence <> \'\' AND t.repeatFrom IS NOT NULL')->setParameter('m', $m)->getResult();
    }

    /** @return array<string, TaskSlot> by day according to the repetition */
    private function exceptions(Task $t): array
    {
        $out = [];
        foreach ($this->em->getRepository(TaskSlot::class)->findBy(['task' => $t]) as $s) {
            if (null !== $s->getOcc()) {
                $out[$s->getOcc()->format('Y-m-d')] = $s;
            }
        }

        return $out;
    }

    private function occurrence(Task $t, ?\DateTimeImmutable $occ): TaskSlot
    {
        $row = null === $occ ? null : ($this->exceptions($t)[$occ->format('Y-m-d')] ?? null);
        if (null !== $row) {
            return $row;
        }
        if (null === $occ || !$this->days($t, $occ->setTime(0, 0), $occ->setTime(0, 0)->modify('+1 day'), $this->state())) {
            throw new NotAllowed('event.gone');
        }

        return new TaskSlot($t, $occ->setTime(0, 0), $t->getRepeatStart(), $t->getMinutes(), $occ->setTime(0, 0));
    }

    private function current(Task $t): ?TaskSlot
    {
        foreach ($this->em->getRepository(TaskSlot::class)->findBy(['task' => $t, 'occ' => null], ['day' => 'DESC']) as $s) {
            if (null !== $s->getDay() && $s->getDay() >= Clock::today()) {
                return $s;
            }
        }

        return null;
    }

    /** Changed series: exceptions from today on are dropped, finished ones stay */
    private function dropFuture(Task $t): void
    {
        foreach ($this->exceptions($t) as $s) {
            if (!$s->isDone() && (null === $s->getDay() || $s->getDay() >= Clock::today())) {
                $this->em->remove($s);
            }
        }
    }

    /** Tasks never overlap: if the time is taken, the new one is placed after it */
    private function free(Member $m, \DateTimeImmutable $day, int $start, int $minutes, Task $t, ?\DateTimeImmutable $occ): int
    {
        foreach ($this->items($m, $day, $day->modify('+1 day')) as $i) {
            $self = $i['task'] === $t && $i['occ']?->format('Y-m-d') === $occ?->format('Y-m-d');
            if (!$self && $start < $i['start'] + $i['minutes'] && $i['start'] < $start + $minutes) {
                $start = $i['start'] + $i['minutes'];
            }
        }
        if ($start + $minutes > 1440) {
            throw new NotAllowed('task.no_room');
        }

        return $start;
    }

    private function allowDay(Task $t, \DateTimeImmutable $day): void
    {
        if ($t->isTeam() && !$t->getSprint()?->isRunning()) {
            throw new NotAllowed('task.sprint_first');
        }
        if ($day < Clock::today()) {
            throw new NotAllowed('task.day_over');
        }
        if ($day > $this->limit($t)) {
            throw new NotAllowed($t->isTeam() ? 'task.after_sprint' : 'task.too_far');
        }
    }

    private function mine(Task $t, Member $me): void
    {
        if ($t->getAssignee() !== $me) {
            throw new NotAllowed('task.not_yours');
        }
    }

    private function state(): string { return Workdays::state($this->em); }
}
