<?php

declare(strict_types=1);

namespace App\Notes;

use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class Notes
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly NoteContent $content, private readonly NoteFiles $files) {}

    public function sees(Member $me, Note $n): bool
    {
        return !$n->isDeleted() && ($n->getOwner() === $me || $n->isSharedAll() || null !== $this->em->getRepository(NoteShare::class)->findOneBy(['note' => $n, 'member' => $me]));
    }

    /** @return list<Note> own, shared with everyone and shared with me, most recently changed first */
    public function visible(Member $me): array { return $this->query($me)->getQuery()->getResult(); }

    /** @return list<array{id: int, title: string}> notes linking to this one, as far as I can see them */
    public function linkedIn(Note $n, Member $me): array
    {
        return $this->query($me)->select('n.id, n.title')->andWhere('n.body LIKE :link')->andWhere('n <> :self')
            ->setParameter('link', '%href="/notes/'.(int) $n->getId().'"%')->setParameter('self', $n)->getQuery()->getArrayResult();
    }

    private function query(Member $me): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('n')->from(Note::class, 'n')
            ->leftJoin(NoteShare::class, 's', 'WITH', 's.note = n AND s.member = :me')
            ->where('n.deletedAt IS NULL')->andWhere('n.owner = :me OR n.sharedAll = true OR s.id IS NOT NULL')
            ->setParameter('me', $me)->orderBy('n.updatedAt', 'DESC')->addOrderBy('n.id', 'DESC');
    }

    /** @return list<Note> most recently deleted first */
    public function trash(Member $me): array
    {
        return array_values(array_filter($this->em->createQueryBuilder()->select('n')->from(Note::class, 'n')
            ->where('n.deletedAt IS NOT NULL')->andWhere('n.owner = :me')
            ->setParameter('me', $me)->orderBy('n.deletedAt', 'DESC')->addOrderBy('n.id', 'DESC')->getQuery()->getResult(), static fn (Note $n) => $n->daysLeft(Clock::today()) > 0));
    }

    public function inTrash(Member $me, Note $n): bool { return $n->isDeleted() && $n->getOwner() === $me && $n->daysLeft(Clock::today()) > 0; }

    public function destroy(Note $n): void
    {
        $this->content->removeImages($n);
        $this->files->clear($n);
        $this->em->remove($n);
    }

    public function purge(): int
    {
        $old = array_filter($this->em->createQueryBuilder()->select('n')->from(Note::class, 'n')->where('n.deletedAt IS NOT NULL')->getQuery()->getResult(), static fn (Note $n) => $n->daysLeft(Clock::today()) <= 0);
        foreach ($old as $n) {
            $this->destroy($n);
        }
        $this->em->flush();

        return \count($old);
    }
}
