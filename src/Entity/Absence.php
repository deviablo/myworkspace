<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Hours only, without a reason. Whole days are in Workplace and take precedence; these times are kept. */
#[ORM\Entity]
#[ORM\Table(name: 'absences')]
#[ORM\Index(columns: ['member_id', 'day'])]
class Absence
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $day,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $start,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $minutes,
        #[ORM\Column(length: 4, options: ['default' => 'away'])]
        private string $kind = 'away',
    ) {
        $this->move($day, $start, $minutes);
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function isAway(): bool { return 'away' === $this->kind; }
    public function getKind(): string { return $this->kind; }
    public function getDay(): \DateTimeImmutable { return $this->day; }
    public function getStart(): int { return $this->start; }
    public function getMinutes(): int { return $this->minutes; }
    public function getEnd(): int { return $this->start + $this->minutes; }
    public function move(\DateTimeImmutable $day, int $start, int $minutes): void { $this->day = $day->setTime(0, 0); $this->start = $start; $this->minutes = $minutes; }
}
