<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Calendar\Holidays;
use App\Entity\Member;
use App\Entity\Sprint;
use App\Entity\Task;
use App\Entity\TaskSlot;
use App\Entity\WorkspaceSettings;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Everything that changes the plan is locked, so nobody can assign tasks while someone else starts the sprint. */
final class Sprints
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Planning $planning) {}

    public function running(): ?Sprint
    {
        return $this->em->getRepository(Sprint::class)->findOneBy(['closedAt' => null]);
    }

    /**
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     */
    public function locked(callable $do): mixed
    {
        return $this->em->wrapInTransaction(function () use ($do) {
            $this->em->find(WorkspaceSettings::class, 1, LockMode::PESSIMISTIC_WRITE);

            return $do();
        });
    }

    public function requirePlanning(): void
    {
        if (null !== $this->running()) {
            throw new NotAllowed('task.running');
        }
    }

    public function start(int $weeks): Sprint
    {
        return $this->locked(function () use ($weeks): Sprint {
            $this->requirePlanning();
            $tasks = array_filter($this->open(), static fn (Task $t) => null !== $t->getAssignee());
            if (!$tasks) {
                throw new NotAllowed('task.nothing_given');
            }
            [$from, $to] = $this->period(Clock::today(), $weeks);
            $s = new Sprint($this->nextNumber(), $from, $to, $weeks);
            $this->em->persist($s);
            foreach ($tasks as $t) {
                $t->joinSprint($s);
            }

            return $s;
        });
    }

    /** Assignments stay, and the sprint number becomes available again */
    public function abort(): void
    {
        $this->locked(function (): void {
            $s = $this->require();
            foreach ($this->em->getRepository(Task::class)->findBy(['sprint' => $s]) as $t) {
                $t->leaveSprint();
                if (!$t->isDone()) {
                    $this->planning->clear($t);
                }
            }
            $this->em->flush();
            $this->em->remove($s);
        });
    }

    public function close(): void
    {
        $this->locked(function (): void {
            $s = $this->require();
            if (Clock::today() < $s->getEndsOn()) {
                throw new NotAllowed('task.not_last_day');
            }
            $all = $this->em->getRepository(Task::class)->findBy(['sprint' => $s], ['position' => 'ASC', 'id' => 'ASC']);
            $open = array_values(array_filter($all, static fn (Task $t) => !$t->isDone()));
            foreach ($open as $t) {
                $this->planning->clear($t);
                $t->carryOver();
            }
            $this->toTop($open);
            $s->close(\count($all) - \count($open), \count($open));
        });
    }

    public function add(Task $t): void
    {
        $this->locked(function () use ($t): void {
            $this->em->persist($t);
            $this->toTop([$t]);
        });
    }

    /** Without $to it returns to the backlog, without $before it goes to the end */
    public function move(int $id, ?Member $to, ?int $before): void
    {
        $this->locked(function () use ($id, $to, $before): void {
            $this->requirePlanning();
            $list = $this->open();
            $me = array_values(array_filter($list, static fn (Task $t) => $t->getId() === $id))[0] ?? throw new NotAllowed('task.gone');
            $me->assign($to);
            $rest = array_values(array_filter($list, static fn (Task $t) => $t !== $me));
            $at = \count($rest);
            foreach ($rest as $i => $t) {
                if ($t->getId() === $before) {
                    $at = $i;
                }
            }
            array_splice($rest, $at, 0, [$me]);
            foreach ($rest as $i => $t) {
                $t->setPosition($i);
            }
        });
    }

    /** Person leaves the workspace: open team tasks return to the backlog, own tasks are deleted, finished ones still count */
    public function leave(Member $m): void
    {
        $this->locked(function () use ($m): void {
            $back = [];
            foreach ($this->em->getRepository(Task::class)->findBy(['assignee' => $m], ['position' => 'ASC', 'id' => 'ASC']) as $t) {
                if (!$t->isTeam()) {
                    $this->em->remove($t);
                } else {
                    if (!$t->isDone()) {
                        $this->planning->clear($t);
                        $back[] = $t;
                    }
                    $t->forget($m);
                }
            }
            foreach ($this->em->getRepository(TaskSlot::class)->findBy(['member' => $m]) as $s) {
                $this->em->remove($s);
            }
            foreach ($this->em->getRepository(Task::class)->findBy(['lastAssignee' => $m]) as $t) {
                $t->forget($m);
            }
            $this->toTop($back);
        });
    }

    /**
     * 5 weekdays per week. Public holidays are not working days, but do not extend the sprint.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public function period(\DateTimeImmutable $from, int $weeks): array
    {
        $days = $this->weekdays($from, $weeks);
        $work = array_values(array_filter($days, $this->isWorkday(...))) ?: $days;

        return [$work[0], $work[\count($work) - 1]];
    }

    /** @return list<\DateTimeImmutable> working days of the sprint, for the mini calendar */
    public function workdays(Sprint $s): array
    {
        $out = [];
        for ($d = $s->getStartsOn(); $d <= $s->getEndsOn(); $d = $d->modify('+1 day')) {
            if ($this->isWorkday($d)) {
                $out[] = $d;
            }
        }

        return $out;
    }

    public function nextNumber(): int
    {
        return 1 + (int) $this->em->createQuery('SELECT MAX(s.number) FROM '.Sprint::class.' s')->getSingleScalarResult();
    }

    /** @return list<Sprint> the last closed ones, oldest first */
    public function history(int $n = 5): array
    {
        return array_reverse($this->em->createQuery('SELECT s FROM '.Sprint::class.' s WHERE s.closedAt IS NOT NULL ORDER BY s.number DESC')->setMaxResults($n)->getResult());
    }

    /** @return list<Task> open team tasks in order, without those of archived projects */
    public function open(): array
    {
        return $this->em->createQuery('SELECT t FROM '.Task::class.' t LEFT JOIN t.project p WHERE t.team = true AND t.doneAt IS NULL AND p.archivedOn IS NULL ORDER BY t.position, t.id')->getResult();
    }

    /** @return non-empty-list<\DateTimeImmutable> */
    private function weekdays(\DateTimeImmutable $from, int $weeks): array
    {
        if (1 !== $weeks && 2 !== $weeks) {
            throw new NotAllowed('task.weeks');
        }
        $out = [];
        for ($d = $from->setTime(0, 0); \count($out) < 5 * $weeks; $d = $d->modify('+1 day')) {
            if ((int) $d->format('N') < 6) {
                $out[] = $d;
            }
        }

        return $out;
    }

    private function isWorkday(\DateTimeImmutable $d): bool
    {
        return (int) $d->format('N') < 6 && !Holidays::isHoliday($d, $this->em->find(WorkspaceSettings::class, 1)?->getHolidayState() ?? '');
    }

    private function require(): Sprint
    {
        return $this->running() ?? throw new NotAllowed('task.ended');
    }

    /** @param list<Task> $tasks */
    private function toTop(array $tasks): void
    {
        $min = (int) $this->em->createQuery('SELECT MIN(t.position) FROM '.Task::class.' t')->getSingleScalarResult();
        foreach ($tasks as $i => $t) {
            $t->setPosition($min - \count($tasks) + $i);
        }
    }
}
