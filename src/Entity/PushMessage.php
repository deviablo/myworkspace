<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Queued notification. The text is only created when sending, so that it is up to date and nothing private is stored here.
 * Sent ones are kept for a day so that nothing arrives twice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'push_messages')]
#[ORM\UniqueConstraint(columns: ['member_id', 'ref'])]
class PushMessage
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    /** remind, invite, booking or mail */
    #[ORM\Column(length: 10)]
    private string $kind;

    #[ORM\Column(length: 80)]
    private string $ref;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Event $event;

    /** @var array<string, mixed> details for the text, depending on the kind */
    #[ORM\Column(type: Types::JSON)]
    private array $data;

    #[ORM\Column]
    private \DateTimeImmutable $dueAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    /** @var list<int> devices that already got it */
    #[ORM\Column(type: Types::JSON)]
    private array $devices = [];

    /** @param array<string, mixed> $data */
    public function __construct(Member $member, string $kind, string $ref, ?Event $event, array $data, \DateTimeImmutable $dueAt)
    {
        [$this->member, $this->kind, $this->ref, $this->event, $this->data, $this->dueAt] = [$member, $kind, $ref, $event, $data, $dueAt];
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getKind(): string { return $this->kind; }
    public function getRef(): string { return $this->ref; }
    public function getEvent(): ?Event { return $this->event; }
    /** @return array<string, mixed> */
    public function getData(): array { return $this->data; }
    public function getDueAt(): \DateTimeImmutable { return $this->dueAt; }
    public function done(\DateTimeImmutable $at): void { $this->doneAt = $at; }
    public function has(PushDevice $d): bool { return \in_array($d->getId(), $this->devices, true); }
    public function gave(PushDevice $d): void { $this->devices[] = (int) $d->getId(); }
    public function again(PushDevice $d): void
    {
        $this->devices = array_values(array_diff($this->devices, [$d->getId()]));
        $this->doneAt = null;
    }
}
