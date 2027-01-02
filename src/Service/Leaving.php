<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\Events;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Notes\Notes;
use App\Tasks\Clock;
use App\Tasks\Sprints;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Someone leaves the workspace: shared things pass to another person, their own are deleted.
 * Nobody gets to see what was private.
 */
final class Leaving
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Events $events,
        private readonly Notes $notes,
        private readonly Avatars $avatars,
        private readonly Sprints $sprints,
    ) {}

    /** @return list<Event|Note> what someone takes over */
    public function handed(Member $m): array
    {
        return [...array_filter($this->upcoming($m), fn (Event $e) => !$e->isPrivate() && $this->people($e)), ...array_filter($this->em->getRepository(Note::class)->findBy(['owner' => $m, 'deletedAt' => null]), fn (Note $n) => $n->isSharedAll() || $this->readers($n))];
    }

    public function cancelled(Member $m): int { return \count(array_filter($this->upcoming($m), fn (Event $e) => ($e->isPrivate() && $this->people($e)) || (($e->isPrivate() || !$this->people($e)) && $this->em->getRepository(EventGuest::class)->findBy(['event' => $e])))); }

    public function hand(Member $m, Member $heir, string $baseUrl): void
    {
        foreach ($this->upcoming($m) as $e) {
            $people = $this->people($e);
            if ($people && !$e->isPrivate()) {
                $e->setOwner($heir);
                foreach (array_filter($people, static fn (EventAttendee $a) => $a->getMember() === $heir) as $own) {
                    $this->em->remove($own);
                }
                continue;
            }
            // Guests get a cancellation while the mailbox still exists, colleagues see the event as cancelled
            $this->events->abandon($e, $baseUrl);
        }
        foreach ($this->em->getRepository(Note::class)->findBy(['owner' => $m, 'deletedAt' => null]) as $n) {
            $readers = $this->readers($n);
            if (!$readers && !$n->isSharedAll()) {
                continue;
            }
            // Whoever did not know the note does not get it now either
            $to = $n->isSharedAll() || isset($readers[(int) $heir->getId()]) ? $heir : array_values($readers)[0]->getMember();
            $n->setOwner($to);
            if (isset($readers[(int) $to->getId()])) {
                $this->em->remove($readers[(int) $to->getId()]);
            }
        }
        $this->sprints->leave($m);
        $this->em->flush();
    }

    public function remove(Member $m): void
    {
        $this->avatars->remove($m);
        foreach ($this->em->getRepository(Note::class)->findBy(['owner' => $m]) as $n) {
            $this->notes->destroy($n);
        }
        $this->em->remove($m);
        $this->em->flush();
    }

    /** @return list<Event> not over yet */
    private function upcoming(Member $m): array
    {
        return $this->em->createQuery('SELECT e FROM '.Event::class.' e WHERE e.owner = :m AND e.cancelledAt IS NULL AND (e.endsAt >= :now OR (e.recurrence <> :none AND (e.repeatUntil IS NULL OR e.repeatUntil >= :day)))')
            ->setParameters(['m' => $m, 'now' => Clock::now(), 'none' => '', 'day' => Clock::today()])->getResult();
    }

    /** @return list<EventAttendee> */
    private function people(Event $e): array { return $this->em->getRepository(EventAttendee::class)->findBy(['event' => $e], ['id' => 'ASC']); }

    /** @return array<int, NoteShare> */
    private function readers(Note $n): array
    {
        $out = [];
        foreach ($this->em->getRepository(NoteShare::class)->findBy(['note' => $n], ['id' => 'ASC']) as $s) {
            $out[(int) $s->getMember()->getId()] = $s;
        }

        return $out;
    }
}
