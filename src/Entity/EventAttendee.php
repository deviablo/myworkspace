<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** An invited event is in the person's calendar right away; they can decline single days or everything from a day on. */
#[ORM\Entity]
#[ORM\Table(name: 'event_attendees')]
#[ORM\UniqueConstraint(columns: ['event_id', 'member_id'])]
class EventAttendee
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $outFrom = null;

    /** @var list<string> individually declined days of a series (Y-m-d) */
    #[ORM\Column(type: Types::JSON)]
    private array $outDays = [];

    /**
     * What the person has not seen yet: invited, date, time, title, place.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $news = ['invited'];

    #[ORM\Column(options: ['default' => false])]
    private bool $dismissed = false;

    public function __construct(Event $event, Member $member)
    {
        $this->event = $event;
        $this->member = $member;
    }

    public function copyTo(Event $e): self
    {
        $x = new self($e, $this->member);
        $x->outFrom = $this->outFrom;
        $x->outDays = $this->outDays;
        $x->news = $this->news;

        return $x;
    }

    public function getId(): ?int { return $this->id; }
    public function getEvent(): Event { return $this->event; }
    public function getMember(): Member { return $this->member; }
    public function isOut(\DateTimeImmutable $day): bool
    {
        return (null !== $this->outFrom && $day->setTime(0, 0) >= $this->outFrom) || \in_array($day->format('Y-m-d'), $this->outDays, true);
    }
    public function decline(\DateTimeImmutable $day, bool $following): void
    {
        if ($following) {
            $this->outFrom = null === $this->outFrom ? $day->setTime(0, 0) : min($this->outFrom, $day->setTime(0, 0));
        } elseif (!\in_array($day->format('Y-m-d'), $this->outDays, true)) {
            $this->outDays[] = $day->format('Y-m-d');
        }
    }
    public function rejoin(\DateTimeImmutable $day): void
    {
        $this->outDays = array_values(array_diff($this->outDays, [$day->format('Y-m-d')]));
        if (null !== $this->outFrom && $day->setTime(0, 0) >= $this->outFrom) {
            $this->outFrom = null;
        }
    }
    public function reset(): void { $this->outFrom = null; $this->outDays = []; }
    /** @return list<string> */
    public function getNews(): array { return $this->news; }
    /**
     * Unseen changes add up; someone newly invited is only told about that.
     *
     * @param list<string> $n
     */
    public function tell(array $n): void { $this->news = ['invited'] === $this->news ? $this->news : array_values(array_unique([...$this->news, ...$n])); }
    public function see(): void { $this->news = []; }
    public function isDismissed(): bool { return $this->dismissed; }
    public function dismiss(): void { $this->dismissed = true; }
}
