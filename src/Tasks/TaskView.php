<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Calendar\PresenceHistory;
use App\Entity\Member;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Prepares tasks for one person. Filtering happens here: other people's own tasks never leave the server,
 * and when someone scheduled something is only visible in their calendar.
 */
final class TaskView
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Planning $planning, private readonly Sprints $sprints, private readonly Origin $origin, private readonly PresenceHistory $presence, private readonly Projects $projects) {}

    /** @return array<string, mixed> everything for the tasks area and the tray next to the calendar */
    public function all(Member $me): array
    {
        $run = $this->sprints->running();
        $team = $this->sprints->open();
        if (null !== $run) {
            $team = [...$team, ...array_filter($this->em->getRepository(Task::class)->findBy(['sprint' => $run], ['position' => 'ASC', 'id' => 'ASC']), static fn (Task $t) => $t->isDone())];
        }
        $tray = $this->planning->tray($me);

        return [
            'sprint' => $this->sprint($run),
            'team' => array_map(fn (Task $t) => $this->json($t, $me), $team),
            'own' => array_map(fn (array $x) => $this->json($x['task'], $me) + ['occ' => $x['occ']?->format('Y-m-d'), 'back' => $x['back']], $tray['own']),
            'todo' => array_map(static fn (array $x) => ['id' => $x['task']->getId(), 'back' => $x['back']], $tray['sprint']),
            'next' => $this->next($me),
            'projects' => array_map(self::project(...), $this->projects->all(false)),
            'archive' => $this->archive(),
            'history' => array_map(static fn (Sprint $s) => ['n' => $s->getNumber(), 'done' => $s->getDoneCount(), 'open' => $s->getOpenCount()], $this->sprints->history()),
            'durations' => Task::DURATIONS,
        ];
    }

    /** @return array<string, mixed> */
    public function json(Task $t, Member $me): array
    {
        return [
            'id' => $t->getId(), 'title' => $t->getTitle(), 'note' => $t->getNote(), 'minutes' => $t->getMinutes(), 'team' => $t->isTeam(),
            'who' => $t->getAssignee()?->getId(), 'done' => $t->isDone(), 'inSprint' => null !== $t->getSprint(),
            'last' => $t->getLastAssignee()?->getId(), 'open' => $t->getOpenSprints(),
            'private' => $t->isPrivate(), 'repeat' => $t->getRepeat(), 'days' => $t->getWeekdays(), 'project' => $t->getProject()?->getId(), 'planned' => null !== $t->getRepeatFrom(),
            'origin' => $this->origin->json($t, $me),
        ];
    }

    /**
     * Tasks in the calendar: own ones in full, those of others only with title and time, private ones just busy, without a title.
     *
     * @return list<array<string, mixed>>
     */
    public function calendar(Member $me, Member $of, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach ($this->planning->items($of, $from, $to) as $i) {
            $t = $i['task'];
            $x = ['who' => $of->getId(), 'day' => $i['day']->format('Y-m-d'), 'start' => $i['start'], 'minutes' => $i['minutes']];
            if ($of === $me) {
                $out[] = $x + ['task' => $t->getId(), 'occ' => $i['occ']?->format('Y-m-d'), 'title' => $t->getTitle(), 'note' => $t->getNote(), 'team' => $t->isTeam(),
                    'private' => $t->isPrivate(), 'repeat' => $t->getRepeat(), 'days' => $t->getWeekdays(), 'project' => $t->getProject()?->getId(), 'done' => $i['done'], 'missed' => $i['missed'], 'origin' => $this->origin->json($t, $me)];
            } elseif (!$i['missed']) {
                $busy = $t->isPrivate() || !$of->isShowDetails();
                $out[] = $x + ['title' => $busy ? null : $t->getTitle(), 'busy' => $busy];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function sprint(?Sprint $run): array
    {
        $today = Clock::today();
        $f = static fn (\DateTimeImmutable $d) => $d->format('Y-m-d');
        if (null !== $run) {
            return ['n' => $run->getNumber(), 'running' => true, 'weeks' => $run->getWeeks(), 'start' => $f($run->getStartsOn()), 'end' => $f($run->getEndsOn()),
                'over' => $today >= $run->getEndsOn(), 'days' => array_map($f, $this->sprints->workdays($run)), 'away' => $this->away($today, $run->getEndsOn())];
        }
        $p = [1 => $this->sprints->period($today, 1), 2 => $this->sprints->period($today, 2)];

        return ['n' => $this->sprints->nextNumber(), 'running' => false, 'over' => false, 'days' => [],
            'next' => array_map(static fn (array $x) => ['start' => $f($x[0]), 'end' => $f($x[1])], $p), 'away' => $this->away($today, $p[2][1])];
    }

    /** @return array<int, list<string>> days someone is away, by member ID */
    private function away(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach (array_keys($this->presence->away($from, $to->modify('+1 day'))) as $k) {
            [$id, $day] = explode('|', $k);
            if ($day >= $from->format('Y-m-d') && $day <= $to->format('Y-m-d')) {
                $out[(int) $id][] = $day;
            }
        }

        return $out;
    }

    /**
     * The first slot per task from today on that is still open or was done today.
     *
     * @return list<array<string, mixed>>
     */
    private function next(Member $me): array
    {
        $out = [];
        $today = Clock::today();
        foreach ($this->calendar($me, $me, $today, $today->modify('+32 days')) as $x) {
            if (!$x['done'] || $x['day'] === $today->format('Y-m-d')) {
                $out[$x['task']] ??= $x;
            }
        }

        return array_values($out);
    }

    /** @return array{id: int|null, name: string, color: string} */
    private static function project(Project $p): array { return ['id' => $p->getId(), 'name' => $p->getName(), 'color' => $p->getColor()]; }

    /** @return list<array<string, mixed>> with the day it disappears and its open tasks */
    private function archive(): array
    {
        $list = $this->projects->all(true);
        $open = $list ? $this->projects->open() : [];

        return array_map(static fn (Project $p) => self::project($p) + ['until' => $p->getGoneOn()?->format('Y-m-d'), 'tasks' => (int) ($open[$p->getId()] ?? 0)], $list);
    }
}
