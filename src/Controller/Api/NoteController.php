<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteFile;
use App\Entity\NotePin;
use App\Entity\NoteShare;
use App\Entity\Task;
use App\Notes\NoteContent;
use App\Notes\NoteFiles;
use App\Service\Full;
use App\Notes\Notes;
use App\Tasks\Clock;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/notes')]
final class NoteController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly NoteContent $content, private readonly Notes $notes, private readonly NoteFiles $files) {}

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $me = $this->me();
        $notes = $this->notes->visible($me);
        $shares = $this->sharesOf($notes);

        $pins = array_map(static fn (NotePin $p) => $p->getNote()->getId(), $this->em->getRepository(NotePin::class)->findBy(['member' => $me]));

        return new JsonResponse(array_map(fn (Note $n) => $this->noteJson($n, $me, $shares[$n->getId()] ?? [], false) + ['pinned' => \in_array($n->getId(), $pins, true)], $notes));
    }

    #[Route('/search', methods: ['GET'])]
    public function search(Request $r): JsonResponse
    {
        $me = $this->me();
        $q = mb_strtolower(trim(self::str($r->query->get('q'))));
        if (mb_strlen($q) < 2) {
            return new JsonResponse([]);
        }
        $hits = array_values(array_filter($this->notes->visible($me), static fn (Note $n) => str_contains(mb_strtolower($n->getTitle().' '.NoteContent::text($n->getBody())), $q)));

        return new JsonResponse(array_map(fn (Note $n) => $this->noteJson($n, $me, [], false), \array_slice($hits, 0, 8)));
    }

    #[Route('/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function show(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $n = $this->note($id, $me);

        return new JsonResponse($this->noteJson($n, $me, $this->sharesOf([$n])[$n->getId()] ?? [], true) + ['pinned' => null !== $this->pin($n, $me), 'tasks' => $this->tasks($n, $me)]
            // The poll every few seconds should not search all notes each time
            + ($r->query->getBoolean('poll') ? [] : ['links' => $this->notes->linkedIn($n, $me)]));
    }

    #[Route('/{id}/tasks', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function links(int $id): JsonResponse { return new JsonResponse($this->tasks($this->note($id, $this->me()), $this->me())); }

    #[Route('/{id}/pin', methods: ['PUT'], requirements: ['id' => '\d{1,18}'])]
    public function setPin(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $n = $this->note($id, $me);
        $on = !empty($this->body($r)['on']);
        $pin = $this->pin($n, $me);
        if ($on && null === $pin) {
            $this->em->persist(new NotePin($n, $me));
        } elseif (!$on && null !== $pin) {
            $this->em->remove($pin);
        }
        $this->em->flush();

        return new JsonResponse(['pinned' => $on]);
    }


    #[Route('/trash', methods: ['GET'])]
    public function trash(): JsonResponse
    {
        return new JsonResponse(array_map(fn (Note $n) => $this->trashJson($n, false), $this->notes->trash($this->me())));
    }

    #[Route('/trash/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function showTrash(int $id): JsonResponse { return new JsonResponse($this->trashJson($this->trashed($id), true)); }

    #[Route('/trash/{id}/restore', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function restore(int $id): JsonResponse
    {
        $n = $this->trashed($id);
        $n->restore();
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/trash/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function destroy(int $id): JsonResponse
    {
        $this->notes->destroy($this->trashed($id));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($r);
        $n = new Note($me);
        $n->change($me, self::str($b['title'] ?? ''), '');
        $n->release($me);
        $this->em->persist($n);
        $this->em->flush();

        return new JsonResponse($this->noteJson($n, $me, [], true) + ['pinned' => false, 'tasks' => []]);
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($r);

        return $this->em->wrapInTransaction(function () use ($id, $me, $b): JsonResponse {
            // Two at once: the second waits and then sees the new version
            $n = $this->note($id, $me);
            $this->em->refresh($n, LockMode::PESSIMISTIC_WRITE);

            return $this->write($n, $me, $b);
        });
    }

    /** @param array<string, mixed> $b */
    private function write(Note $n, Member $me, array $b): JsonResponse
    {
        $other = $n->editingOther($me);
        if (null !== $other || (int) ($b['version'] ?? 0) !== $n->getVersion()) {
            return new JsonResponse(['error' => null !== $other ? $this->say('note.writing', ['%name%' => $other->getFirstName()]) : $this->say('note.changed'),
                'note' => $this->noteJson($n, $me, $this->sharesOf([$n])[$n->getId()] ?? [], true) + ['pinned' => null !== $this->pin($n, $me), 'tasks' => $this->tasks($n, $me)]], 409);
        }
        if (mb_strlen($body = self::str($b['body'] ?? '')) > Note::MAX_BODY) {
            return $this->fail('note.too_long');
        }
        $n->change($me, isset($b['title']) ? self::str($b['title']) : null, isset($b['body']) ? $this->content->clean($body, $n) : null);
        if (!empty($b['done'])) {
            $n->release($me);
        }
        $this->em->flush();

        return new JsonResponse(['version' => $n->getVersion(), 'updatedAt' => $n->getUpdatedAt()->format(DATE_ATOM)]);
    }

    #[Route('/{id}/copy', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function copy(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $from = $this->note($id, $me);
        $b = $this->body($r);
        if (mb_strlen($body = self::str($b['body'] ?? '')) > Note::MAX_BODY) {
            return $this->fail('note.too_long');
        }
        $n = new Note($me);
        $this->em->persist($n);
        $this->em->flush();
        try {
            $n->change($me, self::str($b['title'] ?? ''), $this->content->adopt($body, $from, $n));
        } catch (\RuntimeException $e) {
            $this->notes->destroy($n);
            $this->em->flush();

            return $this->fail($e->getMessage());
        }
        $n->release($me);
        $this->em->flush();

        return new JsonResponse(['id' => $n->getId()]);
    }

    #[Route('/{id}/release', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function release(int $id): JsonResponse
    {
        $me = $this->me();
        $this->note($id, $me)->release($me);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{id}/share', methods: ['PUT'], requirements: ['id' => '\d{1,18}'])]
    public function share(int $id, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $me = $this->me();
        $n = $this->note($id, $me);
        if ($n->getOwner() !== $me) {
            return $this->fail('note.share_owner', 403);
        }
        $b = $this->body($r);
        $n->setSharedAll(!empty($b['all']));
        $ids = $n->isSharedAll() ? [] : array_values(array_diff(array_map('intval', (array) ($b['members'] ?? [])), [$me->getId()]));
        foreach ($this->em->getRepository(NoteShare::class)->findBy(['note' => $n]) as $s) {
            if (\in_array($s->getMember()->getId(), $ids, true)) {
                $ids = array_values(array_diff($ids, [$s->getMember()->getId()]));
            } else {
                $this->em->remove($s);
            }
        }
        foreach ($ids as $mid) {
            if ($m = $this->em->find(Member::class, $mid)) {
                $this->em->persist(new NoteShare($n, $m));
            }
        }
        $this->em->flush();

        return new JsonResponse($this->noteJson($n, $me, $this->sharesOf([$n])[$n->getId()] ?? [], true));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function delete(int $id): JsonResponse
    {
        $me = $this->me();
        $n = $this->note($id, $me);
        if ($n->getOwner() !== $me) {
            return $this->fail('note.delete_owner', 403);
        }
        if (null !== ($stop = $this->locked($n))) {
            return $stop;
        }
        $empty = '' === $n->getTitle() && '' === NoteContent::text($n->getBody()) && !str_contains($n->getBody(), '<img') && [] === $this->files->of($n);
        $empty ? $this->notes->destroy($n) : $n->delete(Clock::now());
        $this->em->flush();

        return new JsonResponse(['ok' => true, 'trash' => !$empty]);
    }

    #[Route('/{id}/images', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function upload(int $id, Request $r): JsonResponse
    {
        $n = $this->note($id, $this->me());
        $data = self::str($this->body($r)['image'] ?? '');
        if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,([A-Za-z0-9+/=]+)$#', $data, $m)) {
            return $this->fail('note.image_bad');
        }
        try {
            return new JsonResponse(['src' => $this->content->saveImage($n, (string) base64_decode($m[2], true))]);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage(), $e instanceof Full ? 413 : 422);
        }
    }

    #[Route('/{id}/images/{name}', methods: ['GET'], requirements: ['id' => '\d{1,18}', 'name' => '[a-f0-9]{24}\.(jpg|png|gif|webp)'])]
    public function image(int $id, string $name, Request $req): Response
    {
        $n = $this->em->find(Note::class, $id);
        if (null === $n || (!$this->notes->sees($this->me(), $n) && !$this->notes->inTrash($this->me(), $n))) {
            throw $this->createNotFoundException();
        }
        $path = $this->content->imagePath($n, $name) ?? throw $this->createNotFoundException();
        $r = new BinaryFileResponse($path, 200, ['Content-Type' => NoteContent::MIME[pathinfo($name, \PATHINFO_EXTENSION)], 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox"]);
        // Revalidate every time, otherwise an image would stay available after sharing ends. Costs next to nothing if unchanged.
        $r->setPrivate();
        $r->headers->addCacheControlDirective('no-cache');
        $r->setAutoEtag();
        $r->isNotModified($req);

        return $r;
    }


    #[Route('/{id}/files', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function files(int $id): JsonResponse { return new JsonResponse($this->filesJson($this->note($id, $this->me()))); }

    #[Route('/{id}/files', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function addFile(int $id, Request $r): JsonResponse
    {
        $n = $this->note($id, $this->me());
        if (null !== ($stop = $this->locked($n))) {
            return $stop;
        }
        $f = $r->files->get('file');
        if (!$f instanceof UploadedFile || !$f->isValid()) {
            return $this->fail('mail.upload_failed', 413, ['%mb%' => self::uploadLimit(NoteFiles::MAX_FILE)]);
        }
        try {
            return new JsonResponse($this->files->add($n, $f)->json());
        } catch (Full $e) {
            return $this->fail($e->getMessage(), 413);
        }
    }

    #[Route('/files/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function showFile(int $id, Request $req): Response
    {
        $f = $this->em->find(NoteFile::class, $id);
        if (null === $f || (!$this->notes->sees($this->me(), $f->getNote()) && !$this->notes->inTrash($this->me(), $f->getNote()))) {
            throw $this->createNotFoundException();
        }
        $r = new BinaryFileResponse($this->files->path($f) ?? throw $this->createNotFoundException(), 200, ['Content-Type' => $f->getMime()]);
        self::fileHeaders($r, $f->getName(), $f->getMime(), $req->query->getBoolean('view') && \in_array($f->getMime(), self::VIEWABLE, true));
        $r->setPrivate();
        $r->headers->addCacheControlDirective('no-store');

        return $r;
    }

    /** Separate address, so that continuing to write does not make the removal final at once (assets/app/undo.ts) */
    #[Route('-files/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function removeFile(int $id): JsonResponse
    {
        $f = $this->em->find(NoteFile::class, $id);
        if (null === $f || !$this->notes->sees($this->me(), $f->getNote())) {
            throw $this->createNotFoundException();
        }
        if (null !== ($stop = $this->locked($f->getNote()))) {
            return $stop;
        }
        $this->files->remove($f);

        return new JsonResponse(['ok' => true]);
    }

    private function locked(Note $n): ?JsonResponse
    {
        $other = $n->editingOther($this->me());

        return null === $other ? null : $this->fail('note.writing', 409, ['%name%' => $other->getFirstName()]);
    }

    /** @return list<array{id: int|null, name: string, mime: string, size: int}> */
    private function filesJson(Note $n): array { return array_map(static fn (NoteFile $f) => $f->json(), $this->files->of($n)); }

    private function note(int $id, Member $me): Note
    {
        $n = $this->em->find(Note::class, $id);

        return null !== $n && $this->notes->sees($me, $n) ? $n : throw $this->createNotFoundException();
    }

    private function trashed(int $id): Note
    {
        $n = $this->em->find(Note::class, $id);

        return null !== $n && $this->notes->inTrash($this->me(), $n) ? $n : throw $this->createNotFoundException();
    }

    private function pin(Note $n, Member $me): ?NotePin { return $this->em->getRepository(NotePin::class)->findOneBy(['note' => $n, 'member' => $me]); }

    /** @return list<array<string, mixed>> tasks created from the note: the team's or my own */
    private function tasks(Note $n, Member $me): array
    {
        $tasks = array_filter($this->em->getRepository(Task::class)->findBy(['originNote' => $n], ['id' => 'ASC']), static fn (Task $t) => $t->isTeam() || $t->getAssignee() === $me);

        return array_values(array_map(static fn (Task $t) => ['id' => $t->getId(), 'title' => $t->getTitle(), 'team' => $t->isTeam(), 'done' => $t->isDone()], $tasks));
    }

    /** @return array<string, mixed> */
    private function trashJson(Note $n, bool $full): array
    {
        return $this->noteJson($n, $n->getOwner(), $this->sharesOf([$n])[$n->getId()] ?? [], $full) + ['pinned' => false, 'tasks' => [], 'left' => $n->daysLeft(Clock::today())];
    }

    /**
     * @param list<Note> $notes
     *
     * @return array<int, list<int>> note → people it is shared with individually
     */
    private function sharesOf(array $notes): array
    {
        if (!$notes) {
            return [];
        }
        $out = [];
        foreach ($this->em->getRepository(NoteShare::class)->findBy(['note' => $notes]) as $s) {
            $out[(int) $s->getNote()->getId()][] = (int) $s->getMember()->getId();
        }

        return $out;
    }

    /**
     * @param list<int> $with
     *
     * @return array<string, mixed>
     */
    private function noteJson(Note $n, Member $me, array $with, bool $full): array
    {
        $editing = $n->editingOther($me);
        $body = $n->getBody();

        return [
            'id' => $n->getId(), 'title' => $n->getTitle(), 'owner' => $n->getOwner()->getId(), 'mine' => $n->getOwner() === $me,
            'all' => $n->isSharedAll(), 'with' => $with, 'shared' => $n->isSharedAll() || [] !== $with,
            'version' => $n->getVersion(), 'updatedAt' => $n->getUpdatedAt()->format(DATE_ATOM),
            'updatedBy' => $n->getUpdatedBy()?->getId(), 'updatedByName' => $n->getUpdatedBy()?->getFirstName(),
            'editing' => $editing ? ['id' => $editing->getId(), 'name' => $editing->getFirstName()] : null,
        ] + ($full ? ['body' => NoteContent::html($body), 'files' => $this->filesJson($n)] : ['preview' => mb_substr(NoteContent::text($body), 0, 140)]);
    }
}
