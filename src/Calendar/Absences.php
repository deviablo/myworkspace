<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Absence;
use App\Entity\Member;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Away or working from home for part of a working day. A whole day (PresenceHistory) always wins; existing hours rest until it is
 * taken back. Overlapping times of the same kind are merged, the other kind gives way.
 */
final class Absences
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly PresenceHistory $history) {}

    /**
     * @param list<Member> $members
     *
     * @return list<Absence> including resting ones
     */
    public function of(array $members, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $members ? $this->em->createQuery('SELECT a FROM '.Absence::class.' a WHERE a.member IN (:m) AND a.day >= :a AND a.day < :b ORDER BY a.day, a.start')
            ->setParameters(['m' => $members, 'a' => $from->setTime(0, 0), 'b' => $to])->getResult() : [];
    }

    /**
     * Without days the person is away completely.
     *
     * @param list<Member> $members
     *
     * @return list<Absence>
     */
    public function active(array $members, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $list = $this->of($members, $from, $to);
        $away = $list ? $this->history->away($from->setTime(0, 0), $to) : [];

        return array_values(array_filter($list, static fn (Absence $a) => $a->isAway() && !isset($away[$a->getMember()->getId().'|'.$a->getDay()->format('Y-m-d')])));
    }

    /**
     * Without days that already have a whole-day entry.
     *
     * @param list<Member> $members
     *
     * @return list<Absence>
     */
    public function home(array $members, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $list = array_filter($this->of($members, $from, $to), static fn (Absence $a) => !$a->isAway());
        $whole = $list ? $this->history->places($members, $from->setTime(0, 0), $to) : [];

        return array_values(array_filter($list, static fn (Absence $a) => !isset($whole[$a->getMember()->getId().'|'.$a->getDay()->format('Y-m-d')])));
    }

    /** Errors are thrown as message keys. */
    public function put(Member $m, ?Absence $a, \DateTimeImmutable $day, int $start, int $minutes, string $kind = 'away'): Absence
    {
        $day = $day->setTime(0, 0);
        $next = $day->modify('+1 day');
        if ($start < 0 || $minutes < 15 || $start + $minutes > 1440 || $day > Clock::today()->modify('+2 years')) {
            throw new \InvalidArgumentException('api.bad_range');
        }
        if (min($day, $a?->getDay() ?? $day) < $this->history->editableFrom()) {
            throw new \InvalidArgumentException('event.day_locked');
        }
        $kind = $a?->getKind() ?? $kind;
        $whole = $this->history->places([$m], $day, $next)[$m->getId().'|'.$day->format('Y-m-d')] ?? null;
        if ('away' === $whole || $kind === $whole) {
            throw new \InvalidArgumentException('away' === $whole ? 'event.already_away' : 'event.already_home');
        }
        // On the same day the time can still be changed, even if that day has become a day off
        if ($day != $a?->getDay() && !$this->history->canMark($m, $day)) {
            throw new \InvalidArgumentException('event.no_workday');
        }
        $end = $start + $minutes;
        $others = array_filter($this->of([$m], $day, $next), static fn (Absence $x) => $x !== $a);
        foreach ($others as $x) {
            if ($x->getKind() === $kind && $x->getStart() <= $end && $x->getEnd() >= $start) {
                [$start, $end] = [min($start, $x->getStart()), max($end, $x->getEnd())];
                $this->em->remove($x);
            }
        }
        foreach ($others as $x) {
            if ($x->getKind() !== $kind && $x->getStart() < $end && $x->getEnd() > $start) {
                $this->cut($x, $start, $end);
            }
        }
        if (null === $a) {
            $this->em->persist($a = new Absence($m, $day, $start, $end - $start, $kind));
        } else {
            $a->move($day, $start, $end - $start);
        }
        $this->em->flush();

        return $a;
    }

    /** Skips days that are already fully away or fully of this kind */
    public function putRange(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to, int $start, int $minutes, string $kind): Absence
    {
        $last = null;
        for ($d = $from->setTime(0, 0); $d <= $to; $d = $d->modify('+1 day')) {
            $whole = $this->history->places([$m], $d, $d->modify('+1 day'))[$m->getId().'|'.$d->format('Y-m-d')] ?? null;
            if ($this->history->canMark($m, $d) && 'away' !== $whole && $kind !== $whole) {
                $last = $this->put($m, null, $d, $start, $minutes, $kind);
            }
        }

        return $last ?? throw new \InvalidArgumentException('event.no_workday');
    }

    /** Of the other kind, only what lies before and after remains */
    private function cut(Absence $x, int $start, int $end): void
    {
        [$a, $z] = [$x->getStart(), $x->getEnd()];
        if ($z > $end) {
            $this->em->persist(new Absence($x->getMember(), $x->getDay(), $end, $z - $end, $x->getKind()));
        }
        $a < $start ? $x->move($x->getDay(), $a, $start - $a) : $this->em->remove($x);
    }

    public function remove(Absence $a): void
    {
        if ($a->getDay() < $this->history->editableFrom()) {
            throw new \InvalidArgumentException('event.day_locked');
        }
        $this->em->remove($a);
        $this->em->flush();
    }
}
