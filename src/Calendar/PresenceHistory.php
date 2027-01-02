<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Member;
use App\Entity\Workplace;
use App\Entity\WorkspaceSettings;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Working from home and absence. The future follows the regular home days plus exceptions; past working days are fixed with
 * their actual place, so later changes to the regular days do not alter the past.
 */
final class PresenceHistory
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** First day that can be edited: 1 January of last year, but not before the history begins */
    public function editableFrom(): \DateTimeImmutable
    {
        return max($this->settings()?->getPresenceSince() ?? Clock::today(), Clock::today()->modify('first day of january last year'));
    }

    /**
     * Office days are left out.
     *
     * @param list<Member> $members keyed by "member|day"
     *
     * @return array<string, 'home'|'away'>
     */
    public function places(array $members, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $ws = $this->settings();
        $from = max($from, $ws?->getPresenceSince() ?? Clock::today());
        $fixed = $ws?->getPresenceFixed() ?? Clock::today()->modify('-1 day');
        $rows = [];
        foreach ($this->em->createQuery('SELECT w FROM '.Workplace::class.' w WHERE w.member IN (:m) AND w.day >= :a AND w.day < :b')->setParameters(['m' => $members, 'a' => $from, 'b' => $to])->getResult() as $w) {
            /** @var Workplace $w */
            $rows[$w->getMember()->getId().'|'.$w->getDay()->format('Y-m-d')] = $w->getPlace();
        }
        $out = [];
        for ($d = $from->setTime(0, 0); $d < $to; $d = $d->modify('+1 day')) {
            if (Holidays::isHoliday($d, $this->state())) {
                continue;
            }
            foreach ($members as $m) {
                $k = $m->getId().'|'.$d->format('Y-m-d');
                $place = $rows[$k] ?? ($d > $fixed ? self::usual($m, $d) : 'office');
                if (('home' === $place || 'away' === $place) && ($d <= $fixed || self::works($m, $d))) {
                    $out[$k] = $place;
                }
            }
        }

        return $out;
    }

    /** @return array<string, true> "member|day" with an absence */
    public function away(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach ($this->em->createQuery('SELECT w FROM '.Workplace::class.' w WHERE w.place = \'away\' AND w.day >= :a AND w.day < :b')->setParameters(['a' => $from, 'b' => $to])->getResult() as $w) {
            /** @var Workplace $w */
            $out[$w->getMember()->getId().'|'.$w->getDay()->format('Y-m-d')] = true;
        }

        return $out;
    }

    /** Weekends only for those who work then; public holidays never. */
    public function canMark(Member $m, \DateTimeImmutable $day): bool
    {
        return $day >= $this->editableFrom() && self::works($m, $day) && !Holidays::isHoliday($day, $this->state());
    }

    /**
     * Home and away exclude each other.
     *
     * @param 'home'|'away' $kind
     *
     * @return list<string> days from today on which the person is newly away
     */
    public function mark(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to, string $kind, bool $set): array
    {
        $this->fixPast();
        $end = $to->modify('+1 day');
        $now = $this->places([$m], $from, $end);
        $rows = [];
        foreach ($this->em->createQuery('SELECT w FROM '.Workplace::class.' w WHERE w.member = :m AND w.day >= :a AND w.day < :b')->setParameters(['m' => $m, 'a' => $from, 'b' => $end])->getResult() as $w) {
            /** @var Workplace $w */
            $rows[$w->getDay()->format('Y-m-d')] = $w;
        }
        $new = [];
        for ($d = $from; $d < $end; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            $was = $now[$m->getId().'|'.$ymd] ?? 'office';
            if (!$this->canMark($m, $d) || $set === ($was === $kind)) {
                continue;
            }
            $place = $set ? $kind : ('away' === $kind ? self::usual($m, $d) : 'office');
            $row = $rows[$ymd] ?? null;
            if ($d >= Clock::today() && $place === self::usual($m, $d)) {
                if (null !== $row) {
                    $this->em->remove($row);
                }
            } elseif (null !== $row) {
                $row->setPlace($place);
            } else {
                $this->em->persist(new Workplace($m, $d, $place));
            }
            if ('away' === $place && $d >= Clock::today()) {
                $new[] = $ymd;
            }
        }
        $this->em->flush();

        return $new;
    }

    public function fixPast(?\DateTimeImmutable $today = null): int
    {
        $ws = $this->settings();
        if (null === $ws) {
            return 0;
        }
        $today = ($today ?? Clock::today())->setTime(0, 0);
        $from = $ws->getPresenceFixed()->modify('+1 day');
        if ($from >= $today) {
            return 0;
        }
        $members = $this->em->getRepository(Member::class)->findAll();
        $rows = [];
        foreach ($this->em->createQuery('SELECT w FROM '.Workplace::class.' w WHERE w.day >= :a AND w.day < :b')->setParameters(['a' => $from, 'b' => $today])->getResult() as $w) {
            /** @var Workplace $w */
            $rows[$w->getMember()->getId().'|'.$w->getDay()->format('Y-m-d')] = true;
        }
        $n = 0;
        for ($d = $from; $d < $today; $d = $d->modify('+1 day')) {
            if (Holidays::isHoliday($d, $this->state())) {
                continue;
            }
            foreach ($members as $m) {
                if (isset($rows[$m->getId().'|'.$d->format('Y-m-d')]) || !self::works($m, $d) || $m->getCreatedAt()->setTime(0, 0) > $d) {
                    continue;
                }
                $this->em->persist(new Workplace($m, $d, self::usual($m, $d)));
                ++$n;
            }
        }
        $ws->setPresenceFixed($today->modify('-1 day'));
        $this->em->flush();

        return $n;
    }

    /** @return array{home: int, away: int} days this year up to today, only for the person themselves */
    public function thisYear(Member $m): array
    {
        $n = array_count_values(array_filter($this->yearDays($m), static fn (string $day) => $day <= Clock::today()->format('Y-m-d'), ARRAY_FILTER_USE_KEY));

        return ['home' => $n['home'] ?? 0, 'away' => $n['away'] ?? 0];
    }

    /** @return array<string, 'home'|'away'> the whole current year, only for the person themselves */
    public function yearDays(Member $m): array
    {
        $first = Clock::today()->modify('first day of january this year');
        $out = [];
        foreach ($this->places([$m], $first, $first->modify('+1 year')) as $k => $place) {
            $day = explode('|', $k)[1];
            // Someone who has Wednesdays off was not away on them; working from home was always a working day and stays
            if (('home' === $place && $day < Clock::today()->format('Y-m-d')) || self::works($m, new \DateTimeImmutable($day))) {
                $out[$day] = $place;
            }
        }

        return $out;
    }

    /**
     * Days off in the middle of an absence: someone who has Tuesdays off and is away on Monday and Wednesday cannot be booked
     * on Tuesday either.
     *
     * @return array<string, true>
     */
    public function awayBetween(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $first = $from->setTime(0, 0)->modify('-14 days');
        $places = $this->places([$m], $first, $to->modify('+14 days'));
        $out = [];
        $free = [];
        $before = false;
        for ($d = $first; $d < $to->modify('+14 days'); $d = $d->modify('+1 day')) {
            if (!$this->canMark($m, $d)) {
                $free[] = $d->format('Y-m-d');
                continue;
            }
            $away = 'away' === ($places[$m->getId().'|'.$d->format('Y-m-d')] ?? null);
            $out += $before && $away ? array_fill_keys($free, true) : [];
            [$free, $before] = [[], $away];
        }

        return $out;
    }

    /** @return array<string, string> day => key */
    public function yearHolidays(): array { return Holidays::forYear((int) Clock::today()->format('Y'), $this->state()); }

    /** @return 'home'|'office' according to the regular home days */
    private static function usual(Member $m, \DateTimeImmutable $d): string
    {
        return \in_array((int) $d->format('N') - 1, $m->getHomeofficeDays(), true) ? 'home' : 'office';
    }

        private static function works(Member $m, \DateTimeImmutable $d): bool { return \in_array((int) $d->format('N') - 1, $m->getWorkdays(), true); }

    private function state(): string { return $this->settings()?->getHolidayState() ?? ''; }

    private function settings(): ?WorkspaceSettings
    {
        return $this->em->find(WorkspaceSettings::class, 1);
    }
}
