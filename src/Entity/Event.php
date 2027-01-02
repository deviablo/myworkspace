<?php

declare(strict_types=1);

namespace App\Entity;

use App\Calendar\Recurrence;
use App\Calendar\Weekdays;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Always within one day. Tasks are in TaskSlot, working from home and absence in Workplace. */
#[ORM\Entity]
#[ORM\Table(name: 'events')]
#[ORM\Index(columns: ['starts_at'])]
#[ORM\Index(columns: ['ends_at'])]
class Event
{
    public const REPEAT = ['', 'daily', 'weekly', 'biweekly', 'monthly', 'yearly'];
    /** Minutes kept free before and after, the same on both sides */
    public const BLOCKERS = [0, 15, 30, 45, 60, 90, 120];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $owner;

    #[ORM\Column(length: 200)]
    private string $title = '';

    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private \DateTimeImmutable $endsAt;

    /** '', daily, weekly, biweekly, monthly, yearly */
    #[ORM\Column(length: 10, options: ['default' => ''])]
    private string $recurrence = '';

    /** Weekdays of a weekly series, see Weekdays; always includes that of the first occurrence */
    #[ORM\Column(length: 13, options: ['default' => ''])]
    private string $weekdays = '';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $repeatUntil = null;

    /** @var list<string> skipped days of a series (Y-m-d) */
    #[ORM\Column(type: Types::JSON)]
    private array $exdates = [];

    /** Day of the month if a monthly or yearly series starts in a short month (the 31st, starting on 28 February) */
    #[ORM\Column(nullable: true)]
    private ?int $monthDay = null;

    #[ORM\Column(length: 300, options: ['default' => ''])]
    private string $location = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $note = '';

    /** Others see "Beschäftigt" (busy), invited people see everything */
    #[ORM\Column(options: ['default' => false])]
    private bool $private = false;

    /** Minutes before; null = none */
    #[ORM\Column(nullable: true)]
    private ?int $reminder = 15;

    #[ORM\Column(options: ['default' => 0])]
    private int $blocker = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(length: 120, options: ['default' => ''])]
    private string $icalUid = '';

    #[ORM\Column(name: 'ical_sequence', options: ['default' => 0])]
    private int $sequence = 0;

    #[ORM\ManyToOne(targetEntity: MailAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MailAccount $guestAccount = null;

    #[ORM\ManyToOne(targetEntity: BookingLink::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BookingLink $bookingLink = null;

    /** Booked through a booking link: if the guest declines, the event is dropped */
    #[ORM\Column(options: ['default' => false])]
    private bool $booked = false;

    /**
     * News for the owner until they open the event: kind booked or declined.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $hostNews = null;

    /** Created from this mail; identified by Message-ID, as folder and number change when it is moved */
    #[ORM\ManyToOne(targetEntity: MailAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MailAccount $originAccount = null;

    #[ORM\Column(length: 255, options: ['default' => ''])]
    private string $originMessage = '';

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Member $owner, string $title, \DateTimeImmutable $start, \DateTimeImmutable $end)
    {
        $this->owner = $owner;
        $this->setTitle($title);
        $this->setTimes($start, $end);
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** This occurrence as an event of its own; with $series it keeps repeating from here */
    public function split(\DateTimeImmutable $day, bool $series): self
    {
        $s = $this->startsAt->setDate((int) $day->format('Y'), (int) $day->format('n'), (int) $day->format('j'));
        $x = new self($this->owner, $this->title, $s, $s->setTime(0, $this->getStart() + $this->getMinutes()));
        foreach (['location', 'note', 'private', 'reminder', 'blocker', 'guestAccount', 'originAccount', 'originMessage'] as $f) {
            $x->$f = $this->$f;
        }
        if ($series) {
            $x->recurrence = $this->recurrence;
            $x->weekdays = $this->weekdays;
            $x->repeatUntil = $this->repeatUntil;
            $x->monthDay = $this->getMonthDay();
            $x->exdates = array_values(array_filter($this->exdates, static fn (string $d) => $d >= $day->format('Y-m-d')));
        }

        return $x;
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function setOwner(Member $m): void { $this->owner = $m; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void
    {
        $t = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $t)), 0, 200);
        if ('' === $t) {
            throw new \InvalidArgumentException('event.title_missing');
        }
        $this->title = $t;
    }
    public function getStartsAt(): \DateTimeImmutable { return $this->startsAt; }
    public function getEndsAt(): \DateTimeImmutable { return $this->endsAt; }
    public function getStart(): int { return (int) $this->startsAt->format('G') * 60 + (int) $this->startsAt->format('i'); }
    /** Duration by the clock, even when the clocks change; midnight is the end of the day */
    public function getMinutes(): int { return ((int) $this->endsAt->format('G') * 60 + (int) $this->endsAt->format('i') ?: 1440) - $this->getStart(); }
    public function setTimes(\DateTimeImmutable $s, \DateTimeImmutable $e): void
    {
        if ($e <= $s) {
            throw new \InvalidArgumentException('event.end_first');
        }
        $old = '' !== $this->recurrence && $this->startsAt->format('Y-m-d') !== $s->format('Y-m-d') ? [$this->startsAt, $this->getMonthDay()] : null;
        if (null !== $old && '' !== $this->weekdays) {
            $this->moveWeekday($s, $e);

            return;
        }
        $this->startsAt = $s;
        $this->endsAt = $e;
        if (null !== $old) {
            $this->monthDay = null;
            $to = fn (\DateTimeImmutable $day) => Recurrence::nth($s, $this->recurrence, Recurrence::count($old[0], $this->recurrence, $old[1], $day) - 1, $this->getMonthDay());
            $this->exdates = array_map(static fn (string $d) => $to(new \DateTimeImmutable($d))->format('Y-m-d'), $this->exdates);
            $this->repeatUntil = null === $this->repeatUntil ? null : $to($this->repeatUntil)->setTime(0, 0);
        }
    }
    /** The weekday of the first occurrence moves, the others stay. Dragged into another week, all of them move. */
    private function moveWeekday(\DateTimeImmutable $s, \DateTimeImmutable $e): void
    {
        [$was, $from, $to] = [$this->getWeekdays(), Weekdays::of($this->startsAt), Weekdays::of($s)];
        $weeks = Weekdays::weeks($this->startsAt, $s);
        $days = Weekdays::swap($was, $from, $to);
        $last = null === $this->repeatUntil ? 0 : Recurrence::count($this->startsAt, $this->recurrence, 1, $this->repeatUntil, $was);
        $shift = static fn (\DateTimeImmutable $d) => $d->modify(\sprintf('%+d days', 7 * $weeks + (Weekdays::of($d) === $from ? $to - $from : 0)));
        $first = $s;
        foreach ($days as $d) {
            if ($d > $from && $d < Weekdays::of($first)) {
                $first = Weekdays::monday($s)->modify("+$d days");
            }
        }
        $this->exdates = array_map(static fn (string $d) => $shift(new \DateTimeImmutable($d))->format('Y-m-d'), $this->exdates);
        $this->startsAt = $first;
        $this->endsAt = $first->setTime((int) $e->format('G'), (int) $e->format('i'))->modify('00:00' === $e->format('H:i') ? '+1 day' : '+0 day');
        $this->weekdays = \count($days) > 1 ? Weekdays::write($days) : '';
        if (null !== $this->repeatUntil) {
            $this->repeatUntil = \count($days) === \count($was) ? Recurrence::nth($first, $this->recurrence, $last - 1, 1, $days)->setTime(0, 0) : $this->repeatUntil->modify(\sprintf('%+d days', 7 * $weeks));
        }
    }
    /** The days before were weekends or holidays; the rhythm stays the same */
    public function startOn(\DateTimeImmutable $day): void
    {
        $month = \in_array($this->recurrence, ['monthly', 'yearly'], true) ? $this->getMonthDay() : null;
        $minutes = $this->getMinutes();
        $this->startsAt = $day;
        $this->endsAt = $day->setTime(0, $this->getStart() + $minutes);
        $this->monthDay = $month;
    }
    /** @return list<int> several weekdays, otherwise empty */
    public function getWeekdays(): array { return Weekdays::read($this->weekdays); }
    /**
     * If the series starts on a weekday that is not selected, its first occurrence moves to the next selected one.
     *
     * @param list<int> $days
     */
    public function setWeekdays(array $days): void
    {
        if (!\in_array($this->recurrence, ['weekly', 'biweekly'], true) || !$days) {
            $this->weekdays = '';

            return;
        }
        while (!\in_array(Weekdays::of($this->startsAt), $days, true)) {
            $this->startsAt = $this->startsAt->modify('+1 day');
            $this->endsAt = $this->endsAt->modify('+1 day');
        }
        $this->weekdays = \count($days) > 1 ? Weekdays::write($days) : '';
    }
    public function getRepeat(): string { return $this->recurrence; }
    public function getMonthDay(): int { return $this->monthDay ?? (int) $this->startsAt->format('j'); }
    public function setRepeat(string $r): void
    {
        $r = \in_array($r, self::REPEAT, true) ? $r : '';
        if ($r !== $this->recurrence) {
            $this->monthDay = null;
        }
        $this->recurrence = $r;
        if ('weekly' !== $r && 'biweekly' !== $r) {
            $this->weekdays = '';
        }
        if ('' === $this->recurrence) {
            $this->repeatUntil = null;
            $this->exdates = [];
        }
    }
    public function getRepeatUntil(): ?\DateTimeImmutable { return $this->repeatUntil; }
    public function setRepeatUntil(?\DateTimeImmutable $d): void { $this->repeatUntil = $d; }
    /** @return list<string> */
    public function getExdates(): array { return $this->exdates; }
    public function addExdate(string $ymd): void { if (!\in_array($ymd, $this->exdates, true)) { $this->exdates[] = $ymd; } }
    public function getLocation(): string { return $this->location; }
    public function setLocation(string $l): void { $this->location = mb_substr(trim($l), 0, 300); }
    public function getNote(): string { return $this->note; }
    public function setNote(string $n): void { $this->note = mb_substr($n, 0, 5000); }
    public function isPrivate(): bool { return $this->private; }
    public function setPrivate(bool $p): void { $this->private = $p; }
    public function getReminder(): ?int { return $this->reminder; }
    public function setReminder(?int $m): void { $this->reminder = null === $m ? null : max(0, min(10080, $m)); }
    public function getBlocker(): int { return $this->blocker; }
    public function setBlocker(int $m): void
    {
        if (!\in_array($m, self::BLOCKERS, true)) {
            throw new \InvalidArgumentException('event.bad_blocker');
        }
        $this->blocker = $m;
    }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getBookingLink(): ?BookingLink { return $this->bookingLink; }
    public function setBookingLink(?BookingLink $l): void { $this->bookingLink = $l; $this->booked = $this->booked || null !== $l; }
    public function isBooked(): bool { return $this->booked; }
    public function cancel(): void { $this->cancelledAt = new \DateTimeImmutable(); }
    public function getIcalUid(): string
    {
        if ('' === $this->icalUid) {
            $this->icalUid = bin2hex(random_bytes(12)).'@workspace';
        }

        return $this->icalUid;
    }
    public function getSequence(): int { return $this->sequence; }
    public function bumpSequence(): void { ++$this->sequence; }
    public function getGuestAccount(): ?MailAccount { return $this->guestAccount; }
    public function setGuestAccount(?MailAccount $a): void { $this->guestAccount = $a; }
    /** @return array<string, mixed>|null */
    public function getHostNews(): ?array { return $this->hostNews; }
    /** @param array<string, mixed>|null $n */
    public function setHostNews(?array $n): void { $this->hostNews = $n; }
    public function getOriginAccount(): ?MailAccount { return $this->originAccount; }
    public function getOriginMessage(): string { return $this->originMessage; }
    public function fromMail(MailAccount $a, string $messageId): void { $this->originAccount = $a; $this->originMessage = mb_substr($messageId, 0, 255); }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
