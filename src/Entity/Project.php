<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Deleted projects stay in the archive for six months with their open tasks. Rules: App\Tasks\Projects. */
#[ORM\Entity]
#[ORM\Table(name: 'projects')]
class Project
{
    public const COLORS = ['#3a7fc4', '#1f8a63', '#a3548f', '#d98a00', '#c8504a', '#5b62c9', '#2a9aa3', '#7c6a58'];
    public const KEPT = 6;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(length: 7)]
    private string $color;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $archivedOn = null;

    public function __construct(string $name, string $color)
    {
        $this->rename($name);
        $this->paint($color);
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function rename(string $n): void
    {
        $n = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $n)), 0, 60);
        if ('' === $n) {
            throw new \InvalidArgumentException('project.name_missing');
        }
        $this->name = $n;
    }

    public function getColor(): string { return $this->color; }
    public function paint(string $c): void
    {
        if (!\in_array($c, self::COLORS, true)) {
            throw new \InvalidArgumentException('project.bad_color');
        }
        $this->color = $c;
    }

    public function isArchived(): bool { return null !== $this->archivedOn; }
    public function archive(\DateTimeImmutable $day): void { $this->archivedOn = $day->setTime(0, 0); }
    public function restore(): void { $this->archivedOn = null; }

    /** 31 August becomes the last day of February */
    public function getGoneOn(): ?\DateTimeImmutable
    {
        if (null === $this->archivedOn) {
            return null;
        }
        $first = $this->archivedOn->modify('first day of this month')->modify('+'.self::KEPT.' months');

        return $first->modify('+'.(min((int) $this->archivedOn->format('j'), (int) $first->format('t')) - 1).' days');
    }
}
