<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Absences;
use App\Calendar\Booking;
use App\Calendar\CalendarView;
use App\Calendar\Events;
use App\Calendar\PresenceHistory;
use App\Calendar\Recurrence;
use App\Calendar\Workdays;
use App\Entity\Absence;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\Member;
use App\Tasks\Clock;
use App\Tasks\NotAllowed;
use App\Tasks\Planning;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
final class CalendarController extends ApiBase
{
    public const SHOWN = 3;

    public function __construct(private readonly EntityManagerInterface $em, private readonly CalendarView $view, private readonly Events $events, private readonly PresenceHistory $history, private readonly Absences $absences) {}

    #[Route('/search/events', methods: ['GET'])]
    public function searchEvents(Request $r): JsonResponse
    {
        $q = mb_strtolower(trim((string) $r->query->get('q')));
        $me = $this->me();
        if (mb_strlen($q) < 2) {
            return new JsonResponse([]);
        }
        $out = [];
        $today = Clock::today();
        $state = Workdays::state($this->em);
        foreach ($this->view->events([$me], $today->modify('-10 years'), $today->modify('+1 year')) as [$e, $people]) {
            if (null !== $e->getCancelledAt() || !str_contains(mb_strtolower($e->getTitle()."\n".$e->getLocation()), $q)) {
                continue;
            }
            $ok = static fn (\DateTimeImmutable $day) => $e->getOwner() === $me || !$people[$me->getId()]->isOut($day);
            $next = array_values(array_filter(Recurrence::occurrences($e, $today, $today->modify('+1 year'), $state), static fn (array $o) => $ok($o[0])))[0][0] ?? null;
            $day = $next ?? $e->getStartsAt();
            if ($ok($day)) {
                $out[] = ['id' => $e->getId(), 'day' => $day->format('Y-m-d'), 'start' => $e->getStart(), 'minutes' => $e->getMinutes(), 'title' => $e->getTitle(), 'location' => $e->getLocation(), 'future' => null !== $next];
            }
        }
        usort($out, static fn ($x, $y) => $x['future'] !== $y['future'] ? ($x['future'] ? -1 : 1) : ($x['future'] ? [$x['day'], $x['start']] <=> [$y['day'], $y['start']] : [$y['day'], $y['start']] <=> [$x['day'], $x['start']]));

        return new JsonResponse(\array_slice($out, 0, 5));
    }

    #[Route('/calendar', methods: ['GET'])]
    public function range(Request $r): JsonResponse
    {
        $from = Clock::day($r->query->get('from')) ?? Clock::today()->modify('monday this week');
        $to = Clock::day($r->query->get('to')) ?? $from->modify('+7 days');
        // A good year: the day list on phones loads up to 392 days while scrolling
        if ($to <= $from || $from->diff($to)->days > 400) {
            return $this->fail('api.bad_range');
        }
        $with = array_values(array_unique(array_map('intval', array_filter(explode(',', (string) $r->query->get('with')), 'ctype_digit'))));

        return new JsonResponse($this->view->build($this->me(), $from, $to, \array_slice($with, 0, self::SHOWN)));
    }

    #[Route('/events', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        return $this->change(fn (): array => $this->events->create($this->me(), $this->body($r), $r->getSchemeAndHttpHost()));
    }

    #[Route('/events/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $ev = $this->own($id);

        return $this->change(fn (): array => $this->events->change($ev, $this->body($r), $r->getSchemeAndHttpHost()));
    }

    #[Route('/events/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function delete(int $id, Request $r): JsonResponse
    {
        $ev = $this->own($id);

        return $this->change(function () use ($ev, $r): null {
            $this->events->delete($ev, (string) $r->query->get('scope'), (string) $r->query->get('occ'), $r->getSchemeAndHttpHost());

            return null;
        });
    }

    #[Route('/events/{id}/decline', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function decline(int $id, Request $r): JsonResponse
    {
        $a = $this->attendance($id) ?? throw $this->createNotFoundException();
        $b = $this->body($r);

        return $this->change(function () use ($a, $b): null {
            $this->events->decline($a, self::str($b['scope'] ?? ''), self::str($b['occ'] ?? ''), (bool) ($b['back'] ?? false));

            return null;
        });
    }

    #[Route('/events/{id}/seen', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function seen(int $id): JsonResponse
    {
        $a = $this->attendance($id);
        null !== $a ? $a->see() : $this->own($id)->setHostNews(null);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/events/{id}/dismiss', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function dismiss(int $id): JsonResponse
    {
        ($this->attendance($id) ?? throw $this->createNotFoundException())->dismiss();
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Which of the others are taken at this time? Only "busy" or "absent", never with what. */
    #[Route('/availability', methods: ['GET'])]
    public function availability(Request $r, Booking $booking): JsonResponse
    {
        $day = Clock::day($r->query->get('day'));
        $start = $r->query->getInt('start', -1);
        $minutes = $r->query->getInt('minutes');
        if (null === $day || $start < 0 || $minutes < 1 || $start + $minutes > 1440) {
            return $this->fail('api.bad_range');
        }
        $away = $this->history->away($day, $day->modify('+1 day'));
        $members = $this->em->getRepository(Member::class)->findAll();
        foreach ($this->absences->active($members, $day, $day->modify('+1 day')) as $a) {
            if ($a->getStart() < $start + $minutes && $a->getEnd() > $start) {
                $away[$a->getMember()->getId().'|'.$day->format('Y-m-d')] = true;
            }
        }
        $out = [];
        foreach ($members as $m) {
            if ($m === $this->me()) {
                continue;
            }
            if (isset($away[$m->getId().'|'.$day->format('Y-m-d')])) {
                $out[] = ['id' => $m->getId(), 'why' => 'away'];
            } elseif ($booking->isBusy($m, $day->setTime(0, $start), $day->setTime(0, $start + $minutes), $r->query->getInt('skip'))) {
                $out[] = ['id' => $m->getId(), 'why' => 'busy'];
            }
        }

        return new JsonResponse($out);
    }

    #[Route('/reminders', methods: ['GET'])]
    public function reminders(): JsonResponse
    {
        $now = new \DateTimeImmutable();
        $out = [];
        foreach ($this->view->mine($this->me(), $now->setTime(0, 0), $now->setTime(0, 0)->modify('+9 days')) as $e) {
            if ($e['cancelled'] || null === $e['reminder']) {
                continue;
            }
            $at = (new \DateTimeImmutable($e['day']))->setTime(0, $e['start'])->modify('-'.$e['reminder'].' minutes');
            if ($at >= $now->modify('-2 minutes') && $at <= $now->modify('+24 hours')) {
                $out[] = ['id' => $e['id'], 'day' => $e['day'], 'start' => $e['start'], 'title' => $e['title'], 'location' => $e['location'], 'at' => $at->format('Y-m-d\TH:i'), 'minutes' => $e['reminder']];
            }
        }

        return new JsonResponse($out);
    }

    /** tasks: how many tasks still lie in newly absent days */
    #[Route('/presence', methods: ['POST'])]
    public function presence(Request $r, Planning $planning): JsonResponse
    {
        $b = $this->body($r);
        $from = Clock::day($b['from'] ?? null);
        $to = Clock::day($b['to'] ?? $b['from'] ?? null);
        $kind = $b['kind'] ?? '';
        if (null === $from || null === $to || $to < $from || $from->diff($to)->days > 366 || !\in_array($kind, ['home', 'away'], true)) {
            return $this->fail('api.bad_range');
        }
        if ($to < $this->history->editableFrom()) {
            return $this->fail('event.day_locked');
        }
        $away = $this->history->mark($this->me(), $from, $to, $kind, (bool) ($b['set'] ?? true));
        $left = array_filter($away ? $planning->items($this->me(), $from, $to->modify('+1 day')) : [], static fn (array $i) => !$i['done'] && \in_array($i['day']->format('Y-m-d'), $away, true));

        return new JsonResponse(['ok' => true, 'tasks' => \count($left)]);
    }

    #[Route('/absences', methods: ['POST'])]
    public function absence(Request $r): JsonResponse { return $this->putAbsence(null, $r); }

    #[Route('/absences/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function absenceChange(int $id, Request $r): JsonResponse { return $this->putAbsence($this->ownAbsence($id), $r); }

    #[Route('/absences/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function absenceDelete(int $id): JsonResponse
    {
        $a = $this->ownAbsence($id);
        try {
            $this->absences->remove($a);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/settings/calendar', methods: ['GET'])]
    public function settings(): JsonResponse
    {
        $me = $this->me();
        $this->history->fixPast();

        return new JsonResponse([
            'showDetails' => $me->isShowDetails(), 'workdays' => $me->getWorkdays(), 'homeofficeDays' => $me->getHomeofficeDays(),
            'hours' => $me->getHours(), 'year' => $this->history->thisYear($me), 'days' => (object) $this->history->yearDays($me), 'parts' => (object) $this->parts($me), 'holidays' => (object) $this->history->yearHolidays(), 'today' => Clock::today()->format('Y-m-d'),
        ]);
    }

    #[Route('/settings/calendar', methods: ['PUT'])]
    public function settingsUpdate(Request $r, Planning $planning): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($r);
        if (\array_key_exists('showDetails', $b)) {
            $me->setShowDetails((bool) $b['showDetails']);
        }
        if (isset($b['workdays']) || isset($b['homeofficeDays'])) {
            $this->history->fixPast();
        }
        if (isset($b['workdays']) && \is_array($b['workdays'])) {
            $planning->newWorkdays($me);
            $this->em->flush();
            $me->setWorkdays(array_values(array_filter(array_map('intval', $b['workdays']), static fn ($d) => $d >= 0 && $d <= 6)));
        }
        foreach (\is_array($b['hours'] ?? null) ? $b['hours'] : [] as $d => $h) {
            if (!\is_array($h) || !$me->setHoursOn((int) $d, (int) ($h[0] ?? 0), (int) ($h[1] ?? 0))) {
                return $this->fail('api.bad_hours');
            }
        }
        if (isset($b['homeofficeDays']) && \is_array($b['homeofficeDays'])) {
            $me->setHomeofficeDays(array_values(array_map('intval', $b['homeofficeDays'])));
        }
        $this->em->flush();

        return $this->settings();
    }


    private function ownAbsence(int $id): Absence
    {
        $a = $this->em->find(Absence::class, $id);

        return null !== $a && $a->getMember() === $this->me() ? $a : throw $this->createNotFoundException();
    }

    /** @return array<string, list<array{kind: string, start: int, minutes: int}>> days of this year on which something applies to part of the day only */
    private function parts(Member $me): array
    {
        $first = Clock::today()->modify('first day of january this year');
        $places = $this->history->places([$me], $first, $first->modify('+1 year'));
        $out = [];
        foreach ($this->absences->of([$me], $first, $first->modify('+1 year')) as $a) {
            $day = $a->getDay()->format('Y-m-d');
            $whole = $places[$me->getId().'|'.$day] ?? null;
            if ('away' !== $whole && $a->getKind() !== $whole) {
                $out[$day][] = ['kind' => $a->getKind(), 'start' => $a->getStart(), 'minutes' => $a->getMinutes()];
            }
        }

        return $out;
    }

    private function putAbsence(?Absence $a, Request $r): JsonResponse
    {
        $b = $this->body($r);
        $day = Clock::day($b['day'] ?? null);
        if (null === $day || !\is_int($b['start'] ?? null) || !\is_int($b['minutes'] ?? null)) {
            return $this->fail('api.bad_range');
        }
        try {
            $kind = 'home' === ($b['kind'] ?? 'away') ? 'home' : 'away';
            $to = Clock::day($b['to'] ?? null);
            if (null === $a && null !== $to && ($to < $day || $day->diff($to)->days > 366)) {
                return $this->fail('api.bad_range');
            }
            $a = null === $a && null !== $to && $to > $day ? $this->absences->putRange($this->me(), $day, $to, $b['start'], $b['minutes'], $kind) : $this->absences->put($this->me(), $a, $day, $b['start'], $b['minutes'], $kind);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return new JsonResponse(['id' => $a->getId(), 'day' => $a->getDay()->format('Y-m-d'), 'start' => $a->getStart(), 'minutes' => $a->getMinutes(), 'kind' => $a->getKind()]);
    }

    private function own(int $id): Event
    {
        $ev = $this->em->find(Event::class, $id);
        if (!$ev instanceof Event || $ev->getOwner() !== $this->me() || null !== $ev->getCancelledAt()) {
            throw $this->createNotFoundException();
        }

        return $ev;
    }

    private function attendance(int $id): ?EventAttendee
    {
        return $this->em->getRepository(EventAttendee::class)->findOneBy(['event' => $id, 'member' => $this->me()]);
    }

    /**
     * @param callable(): (array{Event, ?string}|null) $do
     */
    private function change(callable $do): JsonResponse
    {
        try {
            [$ev, $warning] = $do() ?? [null, null];
        } catch (\InvalidArgumentException|NotAllowed $e) {
            return $this->fail($e->getMessage());
        }

        return new JsonResponse(null === $ev ? ['ok' => true] : ['id' => $ev->getId(), 'day' => $ev->getStartsAt()->format('Y-m-d'), 'warning' => null === $warning ? null : $this->say($warning)]);
    }
}
