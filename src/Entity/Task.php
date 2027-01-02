<?php

declare(strict_types=1);

namespace App\Entity;

use App\Calendar\Weekdays;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A task: title, duration, optional description.
 * Team task (project task): belongs to a project; without a person it is in the backlog, with one it is assigned, with a sprint committed.
 * Own task (other task): belongs to one person only, never in the backlog or a sprint.
 * TaskSlot holds when it is scheduled. App\Tasks\Planning and App\Tasks\Sprints decide what is allowed.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tasks')]
#[ORM\Index(columns: ['team', 'done_at'])]
class Task
{
    public const DURATIONS = [15, 30, 45, 60, 90, 120, 150, 180, 210, 240];
    public const REPEAT = ['', 'daily', 'weekly', 'biweekly', 'monthly'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $note = '';

    #[ORM\Column]
    private int $minutes;

    #[ORM\Column]
    private bool $team;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $assignee;

    #[ORM\ManyToOne(targetEntity: Sprint::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Sprint $sprint = null;

    /** Team tasks only, and always set there; if missing, the task was done and its project was removed from the archive */
    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Project $project = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $lastAssignee = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $openSprints = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $private = false;

    /** Own tasks only: '', daily, weekly, biweekly, monthly */
    #[ORM\Column(length: 10, options: ['default' => ''])]
    private string $recurrence = '';

    #[ORM\Column(length: 13, options: ['default' => ''])]
    private string $weekdays = '';

    /** Routine: first day, sets the rhythm; without it the routine is not scheduled yet */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $repeatFrom = null;

    #[ORM\Column(nullable: true)]
    private ?int $repeatStart = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $repeatUntil = null;

    #[ORM\ManyToOne(targetEntity: Note::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Note $originNote = null;

    #[ORM\ManyToOne(targetEntity: MailAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MailAccount $originAccount = null;

    /** Message-ID, as folder and number change when the mail is moved */
    #[ORM\Column(length: 255, options: ['default' => ''])]
    private string $originMessage = '';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    private function __construct(string $title, int $minutes, bool $team, ?Member $assignee)
    {
        $this->setTitle($title);
        $this->setMinutes($minutes);
        $this->team = $team;
        $this->assignee = $assignee;
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function forTeam(string $title, int $minutes, Project $project): self
    {
        $t = new self($title, $minutes, true, null);
        $t->setProject($project);

        return $t;
    }

    public static function own(Member $m, string $title, int $minutes): self
    {
        return new self($title, $minutes, false, $m);
    }

    public function getId(): ?int { return $this->id; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void
    {
        $t = mb_substr(trim($t), 0, 200);
        if ('' === $t) {
            throw new \InvalidArgumentException('task.title_missing');
        }
        $this->title = $t;
    }

    public function getNote(): string { return $this->note; }
    public function setNote(string $n): void { $this->note = mb_substr($n, 0, 5000); }
    public function getMinutes(): int { return $this->minutes; }
    public function setMinutes(int $m): void
    {
        if (!\in_array($m, self::DURATIONS, true)) {
            throw new \InvalidArgumentException('task.bad_duration');
        }
        $this->minutes = $m;
    }

    public function isTeam(): bool { return $this->team; }
    public function getAssignee(): ?Member { return $this->assignee; }
    public function getSprint(): ?Sprint { return $this->sprint; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): void { $this->position = $p; }
    public function getLastAssignee(): ?Member { return $this->lastAssignee; }
    public function getOpenSprints(): int { return $this->openSprints; }

    public function getProject(): ?Project { return $this->project; }
    public function setProject(Project $p): void
    {
        $this->teamOnly();
        $this->project = $p;
    }

    public function assign(?Member $m): void
    {
        $this->teamOnly();
        $this->assignee = $m;
    }

    public function joinSprint(Sprint $s): void
    {
        $this->teamOnly();
        $this->sprint = $s;
    }

    public function leaveSprint(): void { $this->sprint = null; }

    public function carryOver(): void
    {
        $this->teamOnly();
        $this->sprint = null;
        $this->lastAssignee = $this->assignee;
        $this->assignee = null;
        ++$this->openSprints;
    }

    /** Person leaves the workspace: open tasks go back to the backlog, finished ones keep their sprint */
    public function forget(Member $m): void
    {
        $this->teamOnly();
        if ($this->lastAssignee === $m) {
            $this->lastAssignee = null;
        }
        if ($this->assignee === $m) {
            $this->assignee = null;
            if (!$this->isDone()) {
                $this->sprint = null;
            }
        }
    }

    public function isDone(): bool { return null !== $this->doneAt; }
    public function getDoneAt(): ?\DateTimeImmutable { return $this->doneAt; }
    public function check(bool $done): void { $this->doneAt = $done ? ($this->doneAt ?? \App\Tasks\Clock::now()) : null; }

    public function isPrivate(): bool { return $this->private; }
    public function setPrivate(bool $p): void { $this->private = $p && !$this->team; }

    public function getRepeat(): string { return $this->recurrence; }
    public function isRoutine(): bool { return '' !== $this->recurrence; }
    public function setRepeat(string $r): void
    {
        if (!\in_array($r, self::REPEAT, true) || ($this->team && '' !== $r)) {
            throw new \InvalidArgumentException('task.bad_repeat');
        }
        $this->recurrence = $r;
        if ('weekly' !== $r && 'biweekly' !== $r) {
            $this->weekdays = '';
        }
        if ('' === $r) {
            $this->repeatFrom = $this->repeatStart = $this->repeatUntil = null;
        }
    }

    /** @return list<int> several weekdays, otherwise empty: then that of the first day counts */
    public function getWeekdays(): array { return Weekdays::read($this->weekdays); }
    /** @param list<int> $days */
    public function setWeekdays(array $days): void { $this->weekdays = \count($days) > 1 && \in_array($this->recurrence, ['weekly', 'biweekly'], true) ? Weekdays::write($days) : ''; }

    public function getRepeatFrom(): ?\DateTimeImmutable { return $this->repeatFrom; }
    public function getRepeatStart(): int { return $this->repeatStart ?? 0; }
    public function getRepeatUntil(): ?\DateTimeImmutable { return $this->repeatUntil; }

    public function setSeries(\DateTimeImmutable $from, int $start): void
    {
        $this->repeatFrom = $from->setTime(0, 0);
        $this->repeatStart = $start;
    }

    public function endSeries(\DateTimeImmutable $lastDay): void { $this->repeatUntil = $lastDay->setTime(0, 0); }

    public function getOriginNote(): ?Note { return $this->originNote; }
    public function getOriginAccount(): ?MailAccount { return $this->originAccount; }
    public function getOriginMessage(): string { return $this->originMessage; }
    public function fromNote(Note $n): void { $this->originNote = $n; }
    public function fromMail(MailAccount $a, string $messageId): void
    {
        $this->originAccount = $a;
        $this->originMessage = mb_substr($messageId, 0, 255);
    }

    private function teamOnly(): void
    {
        if (!$this->team) {
            throw new \LogicException('Own tasks have no place in the backlog.');
        }
    }
}
