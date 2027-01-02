<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * CSRF protection for the UI's API: changing requests need a custom header
 * that other sites cannot set (in addition to SameSite=Strict).
 */
final class ApiGuardSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly TranslatorInterface $t) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 30]];
    }

    public function onRequest(RequestEvent $e): void
    {
        $r = $e->getRequest();
        if (!str_starts_with($r->getPathInfo(), '/api/')) {
            return;
        }
        // Otherwise, when the session expires, Symfony remembers the last background request as the target after sign-in
        $r->headers->set('X-Requested-With', 'XMLHttpRequest');
        if (\in_array($r->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        if ('1' !== $r->headers->get('X-Workspace')) {
            $e->setResponse(new JsonResponse(['error' => $this->t->trans('api.denied', [], null, $r->getLocale())], 403));
        }
    }
}
