<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Entity\Project;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;

/** Open tasks rest in the archive too. After six months the cron job removes both; finished tasks still count. */
final class Projects
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Sprints $sprints) {}

    /** @return list<Project> by name */
    public function all(bool $archived): array
    {
        return $this->em->createQuery('SELECT p FROM '.Project::class.' p WHERE p.archivedOn IS '.($archived ? 'NOT ' : '').'NULL ORDER BY p.name, p.id')->getResult();
    }

    /** If the name already exists, it is the same project */
    public function create(string $name): Project
    {
        $p = new Project($name, Project::COLORS[0]);
        $all = $this->all(false);
        foreach ($all as $x) {
            if (self::same($x, $p)) {
                return $x;
            }
        }
        $used = array_count_values([...Project::COLORS, ...array_map(static fn (Project $x) => $x->getColor(), $all)]);
        $p->paint((string) array_search(min($used), $used, true));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    public function get(int $id): Project
    {
        $p = $this->em->find(Project::class, $id);
        if (null === $p || $p->isArchived()) {
            throw new NotAllowed('project.gone');
        }

        return $p;
    }

    public function rename(Project $p, string $name): void
    {
        $p->rename($name);
        foreach ($this->all(false) as $x) {
            if ($x !== $p && self::same($x, $p)) {
                throw new \InvalidArgumentException('project.name_taken');
            }
        }
    }

    public function nextColor(Project $p): void
    {
        $p->paint(Project::COLORS[((int) array_search($p->getColor(), Project::COLORS, true) + 1) % \count(Project::COLORS)]);
    }

    /** Tasks of the running sprint must not disappear in the middle of someone's work */
    public function archive(Project $p): void
    {
        $run = $this->sprints->running();
        if (null !== $run && $this->em->getRepository(Task::class)->count(['project' => $p, 'sprint' => $run]) > 0) {
            throw new NotAllowed('project.in_sprint');
        }
        $p->archive(Clock::today());
    }

    /** If a sprint is running, assigned tasks go to the backlog: they can only join the next one */
    public function restore(int $id): void
    {
        $p = $this->em->find(Project::class, $id) ?? throw new NotAllowed('project.gone');
        $p->restore();
        if (null !== $this->sprints->running()) {
            foreach ($this->em->getRepository(Task::class)->findBy(['project' => $p, 'doneAt' => null]) as $t) {
                $t->assign(null);
            }
        }
    }

    /** @return array<int, int> open tasks per project */
    public function open(): array
    {
        return array_column($this->em->createQuery('SELECT IDENTITY(t.project) id, COUNT(t.id) n FROM '.Task::class.' t WHERE t.project IS NOT NULL AND t.doneAt IS NULL GROUP BY t.project')->getArrayResult(), 'n', 'id');
    }

    public function sweep(): void
    {
        foreach ($this->all(true) as $p) {
            if ($p->getGoneOn() > Clock::today()) {
                continue;
            }
            foreach ($this->em->getRepository(Task::class)->findBy(['project' => $p, 'doneAt' => null]) as $t) {
                $this->em->remove($t);
            }
            $this->em->remove($p);
        }
        $this->em->flush();
    }

    private static function same(Project $a, Project $b): bool { return mb_strtolower($a->getName()) === mb_strtolower($b->getName()); }
}
