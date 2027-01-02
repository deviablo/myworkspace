<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $h = $event->getResponse()->headers;
        $h->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $h->set('X-Content-Type-Options', 'nosniff');
        // Mail content is shown in a sandboxed frame of our own page
        $h->set('X-Frame-Options', $h->has('X-Frame-Options') ? (string) $h->get('X-Frame-Options') : 'DENY');
        $h->set('Referrer-Policy', 'no-referrer');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if (!$h->has('Content-Security-Policy') && !str_starts_with($event->getRequest()->getPathInfo(), '/_')) {
            $h->set('Content-Security-Policy', "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; font-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
        }
        if ($event->getRequest()->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000');
        }
    }
}
