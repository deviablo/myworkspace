<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Subscriptions;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/subscriptions')]
final class SubscriptionController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Subscriptions $subs) {}

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        $have = $this->em->getRepository(Subscription::class)->findBy(['member' => $me]);
        if (\count($have) >= Subscription::MAX) {
            return $this->fail('subscription.max', 409);
        }
        $url = Subscriptions::normalize(self::str($b['url'] ?? ''));
        try {
            $res = $this->subs->fetch($url);
        } catch (\Throwable $e) {
            return $this->fail(Subscriptions::reason($e));
        }
        $color = array_values(array_diff(Subscription::COLORS, array_map(static fn (Subscription $s) => $s->getColor(), $have)))[0] ?? Subscription::COLORS[0];
        $s = new Subscription($me, $url, trim(self::str($b['name'] ?? '')) ?: $res['name'] ?: $this->say('subscription.name'), $color);
        $s->setBlocking((bool) ($b['blocking'] ?? false));
        $this->em->persist($s);
        $this->em->flush();
        $this->subs->store($s, $res['events']);
        $s->fetched($res['etag'], $res['cut']);
        $this->em->flush();

        return new JsonResponse($s->json());
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $s = $this->own($id);
        $b = $this->body($r);
        if (isset($b['name'])) {
            $s->setName(self::str($b['name']));
        }
        if (isset($b['blocking'])) {
            $s->setBlocking((bool) $b['blocking']);
        }
        if (isset($b['shown'])) {
            $s->setShown((bool) $b['shown']);
        }
        $this->em->flush();

        return new JsonResponse($s->json());
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function delete(int $id): JsonResponse
    {
        $this->em->remove($this->own($id));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/refresh', methods: ['POST'])]
    public function refresh(Request $r): JsonResponse
    {
        $r->getSession()->save();

        return new JsonResponse(['refreshed' => $this->subs->refreshDue($this->me(), until: microtime(true) + 15)]);
    }

    private function own(int $id): Subscription
    {
        return $this->em->getRepository(Subscription::class)->findOneBy(['id' => $id, 'member' => $this->me()]) ?? throw $this->createNotFoundException();
    }
}
