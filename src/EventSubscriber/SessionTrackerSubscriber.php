<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Install\InstallState;
use App\Security\Devices;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SessionTrackerSubscriber implements EventSubscriberInterface
{
    private const HALF = '_ws_half', HALF_SECONDS = 900;

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly InstallState $state,
        private readonly Devices $devices,
        private readonly \App\Push\PushDevices $push,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $t,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // after the firewall (priority 8)
        return [KernelEvents::REQUEST => ['onRequest', 0], LoginSuccessEvent::class => 'onPassword'];
    }

    public function onPassword(LoginSuccessEvent $e): void
    {
        $m = $e->getUser();
        if ($m instanceof Member && $e->getAuthenticatedToken() instanceof TwoFactorTokenInterface) {
            $e->getRequest()->getSession()->set(self::HALF, [$m->proof(), time()]);
        }
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->state->isInstalled()) {
            return;
        }
        $token = $this->security->getToken();
        $user = $token?->getUser();
        if (!$user instanceof Member) {
            return;
        }
        $req = $event->getRequest();
        if ($token instanceof TwoFactorTokenInterface) {
            $half = $req->getSession()->get(self::HALF);
            if (!\is_array($half) || !hash_equals($half[0], $user->proof()) || $half[1] < time() - self::HALF_SECONDS) {
                $req->getSession()->invalidate();
                $this->security->logout(false);
                $event->setResponse(new RedirectResponse($this->urls->generate('app_login')));
            }

            return;
        }
        if (!$req->hasSession() || !$req->getSession()->isStarted() && !$req->cookies->has($req->getSession()->getName())) {
            return;
        }
        $session = $req->getSession();
        $id = $session->getId();
        if ('' === $id) {
            return;
        }
        $row = $this->em->find(MemberSession::class, $id);
        $series = Devices::series($req->cookies->get('REMEMBERME'));
        if (null === $row) {
            if ($session->get('_ws_sid') === $id) {
                $session->invalidate();
                $this->security->logout(false);

                return;
            }
            // The same device replaces its old entry: same "stay signed in" series, this browser's previous session, or the same browser without an active session.
            $old = $session->get('_ws_sid');
            foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $user]) as $prev) {
                $idle = $prev->getLastSeen() < new \DateTimeImmutable('-'.MemberSession::IDLE.' seconds');
                if ($prev->getSessionId() === $old || (null !== $series && $prev->getRememberSeries() === $series)
                    // With "stay signed in" it is certainly another device with the same browser
                    || ($idle && null === $prev->getRememberSeries() && $prev->getAgent() === mb_substr((string) $req->headers->get('User-Agent', ''), 0, 160))) {
                    $this->em->remove($prev);
                    // An identical browser on another device keeps its notifications
                    if ($prev->getSessionId() === $old || (null !== $series && $prev->getRememberSeries() === $series)) {
                        $this->push->moveSession($prev->getSessionId(), $id);
                    }
                }
            }
            $this->em->flush();
            if ($this->devices->isFull($user)) {
                if (str_starts_with($req->getPathInfo(), '/login/devices') || '/logout' === $req->getPathInfo()) {
                    return;
                }
                $event->setResponse(str_starts_with($req->getPathInfo(), '/api/')
                    ? new JsonResponse(['error' => $this->t->trans('auth.devices')], 409)
                    : new RedirectResponse($this->urls->generate('devices_full')));

                return;
            }
            $session->set('_ws_sid', $id);
            $row = new MemberSession($id, $user, (string) $req->headers->get('User-Agent', ''), $req->cookies->has('REMEMBERME'));
            if (null !== $series) {
                $row->setRememberSeries($series);
            }
            $this->em->persist($row);
            $user->touch();
            $this->em->flush();

            return;
        }
        if (null !== $series && $row->getRememberSeries() !== $series) {
            $row->setRememberSeries($series);
            $this->em->flush();
        }
        if ($row->getLastSeen() < new \DateTimeImmutable('-1 minute')) {
            $row->seen();
            $user->touch();
            $this->em->flush();
        }
    }
}
