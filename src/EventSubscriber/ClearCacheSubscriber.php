<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/** After signing out, nothing stays in the browser cache of a shared computer. Cookies are not touched. */
final class ClearCacheSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array { return [LogoutEvent::class => ['onLogout', -200]]; }

    public function onLogout(LogoutEvent $e): void { $e->getResponse()?->headers->set('Clear-Site-Data', '"cache"'); }
}
