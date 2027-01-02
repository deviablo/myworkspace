<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Every sign-in gives the session a new ID, while an image or background request may still be under way with the old one.
 * Symfony would delete or replace the cookie in response, and if that response arrived last, the person would be signed out again.
 * So such responses leave the cookie alone. An ID without a session does no harm in the browser, the server does not accept it.
 */
final class SessionCookieSubscriber implements EventSubscriberInterface
{
    /** @param array{name?: string} $options */
    public function __construct(private readonly TokenStorageInterface $tokens, #[Autowire('%session.storage.options%')] private readonly array $options) {}

    public static function getSubscribedEvents(): array
    {
        // After Symfony's AbstractSessionListener (-1000)
        return [KernelEvents::RESPONSE => ['onResponse', -1001]];
    }

    public function onResponse(ResponseEvent $e): void
    {
        $path = $e->getRequest()->getPathInfo();
        if (!$e->isMainRequest() || '/logout' === $path || $this->tokens->getToken()?->getUser() instanceof Member) {
            return;
        }
        $h = $e->getResponse()->headers;
        foreach ($h->getCookies() as $c) {
            if ($c->getName() === ($this->options['name'] ?? '') && ($c->isCleared() || str_starts_with($path, '/api/'))) {
                $h->removeCookie($c->getName(), $c->getPath(), $c->getDomain());
            }
        }
    }
}
