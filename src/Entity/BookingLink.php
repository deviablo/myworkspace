<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Booking link: someone outside the workspace books a free time. Valid until deleted, for any number of bookings.
 * Always covers the next 14 days, Monday to Friday. Unless set here, the person's working days and hours apply.
 */
#[ORM\Entity]
#[ORM\Table(name: 'booking_links')]
#[ORM\UniqueConstraint(columns: ['token'])]
class BookingLink
{
    public const KINDS = ['video', 'phone', 'place'];
    public const DURATIONS = [15, 30, 45, 60, 90, 120];
    public const AHEAD = 14;
    public const MAX = 3;
    public const PER_DAY = 8;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $token;

    #[ORM\Column(length: 120)]
    private string $title = '';

    /** Comma-separated: video, phone, place */
    #[ORM\Column(length: 20, options: ['default' => 'video'])]
    private string $kinds = 'video';

    #[ORM\Column(length: 300, options: ['default' => ''])]
    private string $videoUrl = '';

    #[ORM\Column(length: 300, options: ['default' => ''])]
    private string $address = '';

    #[ORM\Column]
    private int $duration = 30;

    #[ORM\Column(options: ['default' => 0])]
    private int $blocker = 0;

    /** 0 = immediately, 1 = from tomorrow */
    #[ORM\Column(name: 'lead_days', options: ['default' => 1])]
    private int $lead = 1;

    /** 0 = no limit */
    #[ORM\Column(options: ['default' => self::PER_DAY])]
    private int $maxPerDay = self::PER_DAY;

    /** @var list<int>|null 0 = Monday … 4 = Friday; null = the person's working days */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $weekdays = null;

    /** Minutes from midnight; null = working hours of the day */
    #[ORM\Column(nullable: true)]
    private ?int $fromTime = null;

    #[ORM\Column(nullable: true)]
    private ?int $toTime = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $owner,
    ) {
        $this->token = bin2hex(random_bytes(12));
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function getToken(): string { return $this->token; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr(trim($t), 0, 120); }
    /** @return list<string> */
    public function getKinds(): array { return array_values(array_intersect(self::KINDS, explode(',', $this->kinds))); }
    /** @param list<string> $k */
    public function setKinds(array $k): void
    {
        $k = array_values(array_intersect(self::KINDS, $k));
        $this->kinds = implode(',', [] !== $k ? $k : ['video']);
    }
    public function getVideoUrl(): string { return $this->videoUrl; }
    public function setVideoUrl(string $u): void { $this->videoUrl = mb_substr(trim($u), 0, 300); }
    public function getAddress(): string { return $this->address; }
    public function setAddress(string $a): void { $this->address = mb_substr(trim($a), 0, 300); }
    public function getDuration(): int { return $this->duration; }
    public function setDuration(int $m): void { $this->duration = \in_array($m, self::DURATIONS, true) ? $m : throw new \InvalidArgumentException('link.bad_duration'); }
    public function getBlocker(): int { return $this->blocker; }
    public function setBlocker(int $m): void { $this->blocker = \in_array($m, Event::BLOCKERS, true) ? $m : throw new \InvalidArgumentException('event.bad_blocker'); }
    public function getLead(): int { return $this->lead; }
    public function setLead(int $days): void { $this->lead = max(0, min(3, $days)); }
    public function getMaxPerDay(): int { return $this->maxPerDay; }
    public function setMaxPerDay(int $n): void { $this->maxPerDay = max(0, min(20, $n)); }
    /** @return list<int>|null */
    public function getWeekdays(): ?array { return $this->weekdays; }
    /** @param list<int>|null $d */
    public function setWeekdays(?array $d): void
    {
        $d = null === $d ? null : array_values(array_intersect([0, 1, 2, 3, 4], $d));
        if ([] === $d) {
            throw new \InvalidArgumentException('link.day_missing');
        }
        $this->weekdays = $d;
    }
    /** @return array{int, int}|null */
    public function getHours(): ?array { return null !== $this->fromTime && null !== $this->toTime ? [$this->fromTime, $this->toTime] : null; }
    /** @param array{int, int}|null $h */
    public function setHours(?array $h): void
    {
        if (null !== $h && ($h[0] < 0 || $h[1] > 1440 || $h[1] <= $h[0])) {
            throw new \InvalidArgumentException('event.end_first');
        }
        [$this->fromTime, $this->toTime] = $h ?? [null, null];
    }
    public function isOpenOn(int $weekday): bool { return $weekday < 5 && \in_array($weekday, $this->weekdays ?? $this->owner->getWorkdays(), true); }
    /** @return array{int, int} start and end on this weekday */
    public function hoursOn(int $weekday): array { return $this->getHours() ?? $this->owner->hoursOn($weekday); }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** Exclusive: today and the next 14 days */
    public static function until(\DateTimeImmutable $now): \DateTimeImmutable { return $now->setTime(0, 0)->modify('+'.(self::AHEAD + 1).' days'); }
}
