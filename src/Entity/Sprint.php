<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sprints')]
class Sprint
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $doneCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $openCount = 0;

    public function __construct(
        #[ORM\Column(unique: true)]
        private int $number,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $startsOn,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $endsOn,
        #[ORM\Column]
        private int $weeks,
    ) {}

    public function getId(): ?int { return $this->id; }
    public function getNumber(): int { return $this->number; }
    public function getStartsOn(): \DateTimeImmutable { return $this->startsOn; }
    public function getEndsOn(): \DateTimeImmutable { return $this->endsOn; }
    public function getWeeks(): int { return $this->weeks; }
    public function isRunning(): bool { return null === $this->closedAt; }
    public function getDoneCount(): int { return $this->doneCount; }
    public function getOpenCount(): int { return $this->openCount; }

    public function close(int $done, int $open): void
    {
        $this->doneCount = $done;
        $this->openCount = $open;
        $this->closedAt = new \DateTimeImmutable();
    }
}
