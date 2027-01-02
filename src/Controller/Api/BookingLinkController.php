<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\GuestInvites;
use App\Entity\BookingLink;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/booking-links')]
final class BookingLinkController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites) {}

    #[Route('', methods: ['GET'])]
    public function list(Request $r): JsonResponse
    {
        return new JsonResponse([
            'links' => array_map(fn (BookingLink $l) => $this->linkJson($l, $r), $this->links()),
            'mailbox' => $this->invites->able($this->me()),
        ]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        if (\count($this->links()) >= BookingLink::MAX) {
            return $this->fail('link.max', 409);
        }

        return $this->save(new BookingLink($this->me()), $r, 201);
    }

    #[Route('/{id}', methods: ['PUT'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $r): JsonResponse
    {
        return $this->save($this->own($id), $r, 200);
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function delete(int $id): JsonResponse
    {
        $this->em->remove($this->own($id));
        $this->em->flush();

        return new JsonResponse(null, 204);
    }

    private function save(BookingLink $l, Request $r, int $status): JsonResponse
    {
        $b = $this->body($r);
        $kinds = array_values(array_intersect(BookingLink::KINDS, array_map(self::str(...), (array) ($b['kinds'] ?? []))));
        $video = \in_array('video', $kinds, true) ? trim(self::str($b['videoUrl'] ?? '')) : '';
        $address = \in_array('place', $kinds, true) ? trim(self::str($b['address'] ?? '')) : '';
        $error = match (true) {
            '' === trim(self::str($b['title'] ?? '')) => 'link.title_missing',
            [] === $kinds => 'link.kind_missing',
            '' !== $video && !preg_match('#^https?://\S+$#i', $video) => 'link.bad_video',
            \in_array('place', $kinds, true) && '' === $address => 'link.address_missing',
            default => null,
        };
        if (null !== $error) {
            return $this->fail($error);
        }
        $l->setTitle(self::str($b['title']));
        $l->setKinds($kinds);
        $l->setVideoUrl($video);
        $l->setAddress($address);
        $l->setLead((int) ($b['lead'] ?? 1));
        $l->setMaxPerDay((int) ($b['maxPerDay'] ?? BookingLink::PER_DAY));
        try {
            $l->setDuration((int) ($b['duration'] ?? 30));
            $l->setBlocker((int) ($b['blocker'] ?? 0));
            $l->setWeekdays(isset($b['weekdays']) && \is_array($b['weekdays']) ? array_values(array_map('intval', $b['weekdays'])) : null);
            $l->setHours(isset($b['from'], $b['to']) ? [(int) $b['from'], (int) $b['to']] : null);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
        $this->em->persist($l);
        $this->em->flush();

        return new JsonResponse($this->linkJson($l, $r), $status);
    }

    /** @return list<BookingLink> */
    private function links(): array { return $this->em->getRepository(BookingLink::class)->findBy(['owner' => $this->me()], ['id' => 'ASC']); }

    private function own(int $id): BookingLink
    {
        return $this->em->getRepository(BookingLink::class)->findOneBy(['id' => $id, 'owner' => $this->me()]) ?? throw $this->createNotFoundException();
    }

    /** @return array<string, mixed> */
    private function linkJson(BookingLink $l, Request $r): array
    {
        return [
            'id' => $l->getId(), 'title' => $l->getTitle(), 'kinds' => $l->getKinds(), 'videoUrl' => $l->getVideoUrl(), 'address' => $l->getAddress(),
            'duration' => $l->getDuration(), 'blocker' => $l->getBlocker(), 'lead' => $l->getLead(), 'maxPerDay' => $l->getMaxPerDay(),
            'weekdays' => $l->getWeekdays(), 'from' => $l->getHours()[0] ?? null, 'to' => $l->getHours()[1] ?? null,
            'url' => $r->getSchemeAndHttpHost().'/book/'.$l->getToken(),
        ];
    }
}
