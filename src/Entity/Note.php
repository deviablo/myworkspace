<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Everyone who sees a note may edit it, but only one person at a time. */
#[ORM\Entity]
#[ORM\Table(name: 'notes')]
class Note
{
    public const MAX_BODY = 1000000;
    /** Seconds it stays locked after the last change, unless the person leaves it earlier */
    public const EDIT_SECONDS = 300;
    public const TRASH_DAYS = 30;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200, options: ['default' => ''])]
    private string $title = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $body = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $sharedAll = false;

    #[ORM\Column(options: ['default' => 1])]
    private int $version = 1;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $updatedBy = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $editingBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $editingAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $owner,
    ) {
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $owner;
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function setOwner(Member $m): void
    {
        foreach (['updatedBy', 'editingBy'] as $f) {
            if ($this->$f === $this->owner) {
                $this->$f = null;
            }
        }
        $this->owner = $m;
    }
    public function getTitle(): string { return $this->title; }
    public function getBody(): string { return $this->body; }
    public function isSharedAll(): bool { return $this->sharedAll; }
    public function setSharedAll(bool $v): void { $this->sharedAll = $v; }
    public function getVersion(): int { return $this->version; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?Member { return $this->updatedBy; }

    public function isDeleted(): bool { return null !== $this->deletedAt; }
    public function restore(): void { $this->deletedAt = null; }

    public function delete(\DateTimeImmutable $at): void
    {
        $this->deletedAt = $at;
        $this->editingBy = null;
        $this->editingAt = null;
    }

    public function daysLeft(\DateTimeImmutable $today): int
    {
        return null === $this->deletedAt ? self::TRASH_DAYS : self::TRASH_DAYS - (int) $this->deletedAt->setTime(0, 0)->diff($today)->format('%r%a');
    }

    public function change(Member $by, ?string $title, ?string $body): void
    {
        if (null !== $title) {
            $this->title = mb_substr(trim($title), 0, 200);
        }
        if (null !== $body) {
            $this->body = $body;
        }
        ++$this->version;
        $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $by;
        $this->editingBy = $by;
        $this->editingAt = $this->updatedAt;
    }

    public function editingOther(Member $me): ?Member
    {
        if (null === $this->editingBy || $this->editingBy === $me || null === $this->editingAt) {
            return null;
        }

        return $this->editingAt > new \DateTimeImmutable('-'.self::EDIT_SECONDS.' seconds') ? $this->editingBy : null;
    }

    public function release(Member $me): void
    {
        if ($this->editingBy === $me) {
            $this->editingBy = null;
            $this->editingAt = null;
        }
    }
}
