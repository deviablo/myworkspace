<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\PushDevice;
use App\Push\Push;
use App\Push\PushDevices;
use App\Push\Vapid;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/push')]
final class PushController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly PushDevices $devices) {}

    #[Route('', methods: ['GET'])]
    public function show(Vapid $vapid): JsonResponse
    {
        return new JsonResponse(['key' => $vapid->publicKey(), 'kinds' => $this->me()->getPushKinds()]);
    }

    #[Route('', methods: ['PUT'])]
    public function kinds(Request $r): JsonResponse
    {
        $b = $this->body($r);
        foreach (Push::KINDS as $k) {
            if (\is_bool($b[$k] ?? null)) {
                $this->me()->setPush($k, $b[$k]);
            }
        }
        $this->em->flush();

        return new JsonResponse(['kinds' => $this->me()->getPushKinds()]);
    }

    /** With check, the browser only asks whether its registration is still valid: if it belonged to someone else, it ends. */
    #[Route('/device', methods: ['POST'])]
    public function register(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $endpoint = self::str($b['endpoint'] ?? '');
        $keys = \is_array($b['keys'] ?? null) ? $b['keys'] : [];
        $auth = self::str($keys['auth'] ?? '');
        if (true === ($b['check'] ?? null)) {
            $d = $this->devices->find($endpoint);
            if (null === $d || $d->getMember() !== $this->me()) {
                if (null !== $d && hash_equals($d->getAuth(), $auth)) {
                    $this->devices->remove($d);
                }

                return new JsonResponse(['on' => false]);
            }
        }
        try {
            $this->devices->register($this->me(), $endpoint, self::str($keys['p256dh'] ?? ''), $auth, $r->getSession()->getId(), (string) $r->headers->get('User-Agent', ''));
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return new JsonResponse(['on' => true]);
    }

    #[Route('/device', methods: ['DELETE'])]
    public function unregister(Request $r): JsonResponse
    {
        if (null !== $d = $this->mine($r)) {
            $this->devices->remove($d);
        }

        return new JsonResponse(['on' => false]);
    }

    #[Route('/test', methods: ['POST'])]
    public function test(Request $r, Push $push): JsonResponse
    {
        $d = $this->mine($r) ?? throw $this->createNotFoundException();
        $r->getSession()->save();

        return $push->test($d) ? new JsonResponse(['ok' => true]) : $this->fail('push.failed', 502);
    }

    private function mine(Request $r): ?PushDevice
    {
        $d = $this->devices->find(self::str($this->body($r)['endpoint'] ?? ''));

        return $d?->getMember() === $this->me() ? $d : null;
    }
}
