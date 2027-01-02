<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Weekdays;
use App\Entity\Member;
use App\Entity\Project;
use App\Entity\Task;
use App\Tasks\NotAllowed;
use App\Tasks\Origin;
use App\Tasks\Planning;
use App\Tasks\Projects;
use App\Tasks\Sprints;
use App\Tasks\TaskView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/tasks')]
final class TaskController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TaskView $view, private readonly Planning $planning, private readonly Sprints $sprints, private readonly Origin $origin, private readonly Projects $projects) {}

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->view->all($this->me()));
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();

        return $this->change(function () use ($b, $me): Task {
            $team = (bool) ($b['team'] ?? false);
            $minutes = (int) ($b['minutes'] ?? 0);
            $title = $this->text($b['title'] ?? '');
            $t = $team ? Task::forTeam($title, $minutes, $this->project($b) ?? throw new \InvalidArgumentException('task.project_missing')) : Task::own($me, $title, $minutes);
            $t->setNote($this->text($b['note'] ?? ''));
            $t->setPrivate((bool) ($b['private'] ?? false));
            $repeat = $this->text($b['repeat'] ?? '');
            $t->setRepeat($repeat);
            $this->origin->set($t, $b, $me);
            $this->sprints->add($t);
            if ('' !== $repeat && isset($b['start'])) {
                $this->planning->start($t, $me, $repeat, Weekdays::clean($b['days'] ?? []), $this->day($b['day'] ?? null), (int) $b['start']);
            }

            return $t;
        });
    }

    /**
     * Changes the content; for own tasks also private, repeat (days = weekdays) and the slot: day and start, for routines with occ
     * for the clicked occurrence; day null = no slot
     */
    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($id, $b): Task {
            $t = $this->task($id);
            $this->editable($t);
            if (isset($b['title'])) {
                $t->setTitle($this->text($b['title']));
            }
            if (isset($b['note'])) {
                $t->setNote($this->text($b['note']));
            }
            if (isset($b['private'])) {
                $this->planning->setPrivate($t, (bool) $b['private']);
            }
            if (isset($b['minutes']) && (int) $b['minutes'] !== $t->getMinutes()) {
                $this->planning->keepPast($t);
                $this->em->flush();
                $t->setMinutes((int) $b['minutes']);
            }
            if ($t->isTeam()) {
                $t->setProject($this->project($b) ?? $t->getProject() ?? throw new \InvalidArgumentException('task.project_missing'));

                return $t;
            }
            $repeat = $this->text($b['repeat'] ?? $t->getRepeat());
            $day = $this->day($b['day'] ?? null);
            $start = isset($b['start']) ? (int) $b['start'] : null;
            $was = $t->isRoutine();
            if ('' !== $repeat || $was) {
                $t = $this->planning->repeat($t, $this->me(), $repeat, $this->day($b['occ'] ?? null), $day, $start, isset($b['days']) ? Weekdays::clean($b['days']) : null);
                $this->planning->requireDays($t);
                $this->em->flush();
            }
            if ('' === $repeat && \array_key_exists('day', $b) && !$t->isDone() && null === $t->getRepeatUntil()) {
                null === $day ? $this->planning->unplace($t, $this->me()) : $this->planning->place($t, $this->me(), $day, $start ?? -1, $t->getMinutes());
            }

            return $t;
        });
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function delete(int $id): JsonResponse
    {
        return $this->change(function () use ($id): null {
            $t = $this->task($id);
            $this->editable($t);
            $this->em->remove($t);

            return null;
        });
    }

    /** While planning: who = person or null (backlog), before = task it should be placed before */
    #[Route('/{id}/move', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function move(int $id, Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($id, $b): null {
            $who = isset($b['who']) ? ($this->em->find(Member::class, $this->number($b['who'])) ?? throw new NotAllowed('task.person_gone')) : null;
            $this->sprints->move($id, $who, isset($b['before']) ? $this->number($b['before']) : null);

            return null;
        });
    }

    #[Route('/{id}/check', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function check(int $id, Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($id, $b): null {
            $this->planning->check($this->task($id), $this->me(), (bool) ($b['done'] ?? true), $this->day($b['occ'] ?? null));

            return null;
        });
    }

    /** day and start (minutes from midnight), minutes optional; without day back to the bar. all: move the whole routine, not just this occurrence */
    #[Route('/{id}/slot', methods: ['PUT'], requirements: ['id' => '\d{1,18}'])]
    public function slot(int $id, Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($id, $b): null {
            $t = $this->task($id);
            $occ = $this->day($b['occ'] ?? null);
            $day = $this->day($b['day'] ?? null);
            if ($t->isRoutine() && null !== $day && null !== $occ && true === ($b['all'] ?? false)) {
                if (isset($b['minutes']) && (int) $b['minutes'] !== $t->getMinutes()) {
                    $this->planning->keepPast($t);
                    $this->em->flush();
                    $t->setMinutes((int) $b['minutes']);
                }
                $this->planning->repeat($t, $this->me(), $t->getRepeat(), $occ, $day, (int) ($b['start'] ?? -1));

                return null;
            }
            null === $day
                ? $this->planning->unplace($t, $this->me(), $occ)
                : $this->planning->place($t, $this->me(), $day, (int) ($b['start'] ?? -1), isset($b['minutes']) ? (int) $b['minutes'] : null, $occ);

            return null;
        });
    }

    #[Route('/projects', methods: ['POST'])]
    public function projectCreate(Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($b): null {
            $this->projects->create($this->text($b['name'] ?? ''));

            return null;
        });
    }

    /** name, color (next colour) or restore (from the archive) */
    #[Route('/projects/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function projectChange(int $id, Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($id, $b): null {
            if (true === ($b['restore'] ?? false)) {
                $this->projects->restore($id);

                return null;
            }
            $p = $this->projects->get($id);
            if (isset($b['name'])) {
                $this->projects->rename($p, $this->text($b['name']));
            }
            if (true === ($b['color'] ?? false)) {
                $this->projects->nextColor($p);
            }

            return null;
        });
    }

    #[Route('/projects/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function projectArchive(int $id): JsonResponse
    {
        return $this->change(function () use ($id): null {
            $this->projects->archive($this->projects->get($id));

            return null;
        });
    }

    #[Route('/sprint/{do}', methods: ['POST'], requirements: ['do' => 'start|abort|close'])]
    public function sprint(string $do, Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->change(function () use ($do, $b): null {
            match ($do) {
                'start' => $this->sprints->start((int) ($b['weeks'] ?? 0)),
                'abort' => $this->sprints->abort(),
                default => $this->sprints->close(),
            };

            return null;
        });
    }

    /**
     * @param callable(): (Task|null) $do
     */
    private function change(callable $do): JsonResponse
    {
        try {
            $t = $this->sprints->locked($do);
        } catch (NotFoundHttpException) {
            return $this->fail('task.gone', 404);
        } catch (NotAllowed $e) {
            return $this->fail($e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return new JsonResponse(['id' => $t?->getId()] + $this->view->all($this->me()));
    }

    private function task(int $id): Task
    {
        $t = $this->em->find(Task::class, $id);
        if (!$t instanceof Task || (!$t->isTeam() && $t->getAssignee() !== $this->me())) {
            throw $this->createNotFoundException();
        }

        return $t;
    }

    /**
     * @param array<string, mixed> $b
     */
    private function project(array $b): ?Project
    {
        if (isset($b['newProject'])) {
            return $this->projects->create($this->text($b['newProject']));
        }

        return isset($b['project']) ? $this->projects->get($this->number($b['project'])) : null;
    }

    private function editable(Task $t): void
    {
        if ($t->isTeam()) {
            $this->sprints->requirePlanning();
        }
        if ($t->isDone() && $t->isTeam()) {
            throw new NotAllowed('task.done');
        }
    }

    private function number(mixed $v): int { return is_numeric($v) ? (int) $v : 0; }

    private function text(mixed $v): string { return \is_scalar($v) ? (string) $v : ''; }

    private function day(mixed $v): ?\DateTimeImmutable
    {
        if (null === $v) {
            return null;
        }

        return \App\Tasks\Clock::day($v) ?? throw new \InvalidArgumentException('api.bad_day');
    }
}
