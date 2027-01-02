<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A task's place in the calendar of the person who scheduled it. It stays with them if someone else gets the task later.
 * Simple task: no occ; at most one slot from today on, earlier ones were missed.
 * Routine: exceptions only, occ = day according to the repetition. Without day, this one occurrence is back in the tray.
 */
#[ORM\Entity]
#[ORM\Table(name: 'task_slots')]
#[ORM\UniqueConstraint(columns: ['task_id', 'occ'])]
#[ORM\Index(columns: ['day'])]
class TaskSlot
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Task::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Task $task,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $day,
        #[ORM\Column]
        private int $start,
        #[ORM\Column]
        private int $minutes,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $occ = null,
    ) {
        $this->member = $task->getAssignee() ?? throw new \LogicException('Only assigned tasks have a place in the calendar.');
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getTask(): Task { return $this->task; }
    public function getDay(): ?\DateTimeImmutable { return $this->day; }
    public function getStart(): int { return $this->start; }
    public function getMinutes(): int { return $this->minutes; }
    public function getOcc(): ?\DateTimeImmutable { return $this->occ; }
    public function isDone(): bool { return null !== $this->doneAt; }
    public function check(bool $done): void { $this->doneAt = $done ? ($this->doneAt ?? \App\Tasks\Clock::now()) : null; }

    public function place(?\DateTimeImmutable $day, int $start, int $minutes): void
    {
        $this->day = $day;
        $this->start = $start;
        $this->minutes = $minutes;
    }
}
