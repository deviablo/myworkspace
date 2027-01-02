<?php

declare(strict_types=1);

namespace App\Entity;

use App\Tasks\Clock;
use Doctrine\ORM\Mapping as ORM;

/** Who takes care of a conversation in a shared mailbox, and who is writing a reply right now (a lock with a heartbeat). Rules: App\Mail\SharedBox. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_threads')]
#[ORM\UniqueConstraint(columns: ['account_id', 'thread_key'])]
class MailThreadState
{
    public const OPEN = 'open';
    public const WORK = 'work';
    public const DONE = 'done';
    public const LIVE_SECONDS = 90;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 10)]
    private string $status = self::OPEN;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $person = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $doneBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $since;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $takenFrom = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $takenSeen = false;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $lockedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $heartbeat = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
        #[ORM\Column(length: 32)]
        private string $threadKey,
    ) {
        $this->since = Clock::now();
    }

    public function getAccount(): MailAccount { return $this->account; }
    public function getThreadKey(): string { return $this->threadKey; }
    public function getStatus(): string { return $this->status; }
    public function getPerson(): ?Member { return $this->person; }
    public function getDoneBy(): ?Member { return $this->doneBy; }
    public function getSince(): \DateTimeImmutable { return $this->since; }
    public function getTakenFrom(): ?Member { return $this->takenFrom; }
    public function isTakenSeen(): bool { return $this->takenSeen; }
    public function seeTaken(): void { $this->takenSeen = true; }

    public function work(Member $m): void
    {
        if (self::WORK === $this->status && $this->person === $m) {
            return;
        }
        $this->takenFrom = self::WORK === $this->status ? $this->person : null;
        $this->takenSeen = false;
        $this->set(self::WORK, $m, null);
    }

    public function open(): void
    {
        $this->takenFrom = null;
        $this->set(self::OPEN, null, null);
    }

    public function done(Member $by): void
    {
        $this->takenFrom = null;
        $this->set(self::DONE, $this->person ?? $by, $by);
    }

    public function set(string $status, ?Member $person, ?Member $doneBy, ?\DateTimeImmutable $since = null): void
    {
        $this->status = \in_array($status, [self::WORK, self::DONE], true) && null !== $person ? $status : self::OPEN;
        $this->person = self::OPEN === $this->status ? null : $person;
        $this->doneBy = self::DONE === $this->status ? $doneBy : null;
        $this->since = $since ?? Clock::now();
    }

    public function writer(): ?Member
    {
        return null !== $this->heartbeat && $this->heartbeat > Clock::now()->modify('-'.self::LIVE_SECONDS.' seconds') ? $this->lockedBy : null;
    }

    public function lock(Member $m): void
    {
        $this->lockedBy = $m;
        $this->heartbeat = Clock::now();
    }

    public function unlock(): void { $this->lockedBy = $this->heartbeat = null; }
}
