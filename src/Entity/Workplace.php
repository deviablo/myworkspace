<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Only exceptions from the regular home days, plus the fixed past. */
#[ORM\Entity]
#[ORM\Table(name: 'workplace')]
#[ORM\UniqueConstraint(columns: ['member_id', 'day'])]
class Workplace
{
    public const PLACES = ['home', 'office', 'away'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 6)]
    private string $place;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $day,
        string $place,
    ) {
        $this->day = $day->setTime(0, 0);
        $this->setPlace($place);
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getDay(): \DateTimeImmutable { return $this->day; }
    public function getPlace(): string { return $this->place; }
    public function setPlace(string $p): void { $this->place = \in_array($p, self::PLACES, true) ? $p : 'office'; }
}
