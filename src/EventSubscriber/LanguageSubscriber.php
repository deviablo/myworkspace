<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Language\Languages;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Translation\LocaleSwitcher;

/** Booking links and reply pages use the browser's language, even if someone from the workspace views them. */
final class LanguageSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly TokenStorageInterface $tokens, private readonly LocaleSwitcher $locale) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 35], KernelEvents::CONTROLLER => 'onController', KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onRequest(RequestEvent $e): void
    {
        if ($e->isMainRequest()) {
            $r = $e->getRequest();
            $r->setLocale(Languages::wanted($r));
        }
    }

    public function onController(ControllerEvent $e): void
    {
        $r = $e->getRequest();
        if (!$e->isMainRequest() || (!str_starts_with($r->getPathInfo(), '/api/') && !\in_array($r->attributes->get('_route'), ['app_home', 'app_spa', 'app_offline', 'devices_full'], true))) {
            return;
        }
        $me = $this->tokens->getToken()?->getUser();
        if ($me instanceof Member) {
            $r->setLocale($me->getLanguage());
            $this->locale->setLocale($me->getLanguage());
        }
    }

    public function onResponse(ResponseEvent $e): void
    {
        $l = $e->getRequest()->query->all()['lang'] ?? null;
        if ($e->isMainRequest() && Languages::valid($l)) {
            $e->getResponse()->headers->setCookie(Languages::remember($l));
        }
    }
}
