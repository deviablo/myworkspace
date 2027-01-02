<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contact;
use App\Entity\Invitation;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Entity\SharedAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Single or Team follows from the number of people: members and open invitations.
 * Two or more work as a team; with only one person left, the workspace is Single.
 */
final class Team
{
    public const KEEP = 'keep';
    public const DELETE = 'delete';

    public function __construct(private readonly EntityManagerInterface $em, private readonly \App\Notes\Notes $notes) {}

    public function people(): int
    {
        return $this->em->getRepository(Member::class)->count([]) + $this->em->getRepository(Invitation::class)->count(['resetFor' => null]);
    }

    public function isSingle(): bool
    {
        return $this->people() < 2;
    }

    public function shrinksToOne(): bool
    {
        return 2 === $this->people();
    }

    /**
     * Null if a team remains or there is nothing to decide.
     *
     * @return array{notes: int, contacts: int}|null
     */
    public function shrinkQuestion(?Member $gone, Member $stay): ?array
    {
        if (!$this->shrinksToOne()) {
            return null;
        }
        $notes = \count($this->notesFrom($gone));
        $contacts = \count($this->boxContacts($stay));

        return $notes + $contacts > 0 ? ['notes' => $notes, 'contacts' => $contacts] : null;
    }

    /**
     * Only $stay is left: shared mailboxes are switched off. Their contacts, and notes of $gone that $stay could see,
     * pass to $stay or are deleted. $stay's own notes are no longer shared afterwards.
     */
    public function shrink(?Member $gone, Member $stay, string $choice): void
    {
        $keep = self::KEEP === $choice;
        $touched = [];
        foreach ($this->notesFrom($gone) as $n) {
            $touched[] = $n;
            if ($keep) {
                $n->setOwner($stay);
                $n->setSharedAll(false);
            } else {
                $this->notes->destroy($n);
            }
        }
        foreach ($this->em->getRepository(Note::class)->findBy(['owner' => $stay, 'sharedAll' => true]) as $n) {
            $n->setSharedAll(false);
        }
        foreach ($this->em->getRepository(NoteShare::class)->findAll() as $s) {
            $this->em->remove($s);
        }
        $contacts = $this->boxContacts($stay, true);
        // Only access is revoked; the mailboxes themselves are kept
        foreach ($this->em->getRepository(SharedAccess::class)->findAll() as $s) {
            $this->em->remove($s);
        }
        // Only address books $stay could see. $stay learns nothing about the others.
        foreach ($contacts as $c) {
            $touched[] = $c;
            $own = $this->em->getRepository(Contact::class)->findOneBy(['owner' => $stay, 'address' => $c->getAddress()]);
            if (!$keep || $c->isDeleted() || (null !== $own && !$own->isDeleted())) {
                $this->em->remove($c);
                continue;
            }
            if (null !== $own) {
                $this->em->remove($own);
            }
            $c->giveTo($stay);
            // So that the same address from a second mailbox finds this contact
            $this->em->flush();
        }
        $this->em->flush();
        // References to $gone (last edited by …) are cleared by the database on removal
        foreach ($touched as $x) {
            if ($this->em->contains($x)) {
                $this->em->detach($x);
            }
        }
    }

    /** @return list<Contact> contacts from the address books of the shared mailboxes $m has access to */
    private function boxContacts(Member $m, bool $withDeleted = false): array
    {
        return $this->em->createQuery('SELECT c FROM '.Contact::class.' c JOIN '.SharedAccess::class.' s WITH s.account = c.account WHERE s.member = :m'.($withDeleted ? '' : ' AND c.deleted = false').' ORDER BY c.id ASC')->setParameter('m', $m)->getResult();
    }

    /** @return list<Note> shared notes of $gone; what is in the bin goes with the person */
    private function notesFrom(?Member $gone): array
    {
        if (null === $gone) {
            return [];
        }
        $out = [];
        foreach ($this->em->getRepository(Note::class)->findBy(['owner' => $gone, 'deletedAt' => null]) as $n) {
            if ($n->isSharedAll() || $this->em->getRepository(NoteShare::class)->count(['note' => $n]) > 0) {
                $out[] = $n;
            }
        }

        return $out;
    }
}
