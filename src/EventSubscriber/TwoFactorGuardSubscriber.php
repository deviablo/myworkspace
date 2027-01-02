<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Security\CodeTries;
use App\Service\Confirm;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/** After 5 wrong app codes the sign-in ends and is blocked for a while (App\Security\CodeTries). */
final class TwoFactorGuardSubscriber implements EventSubscriberInterface
{
    private const LOCKED = '_ws_2fa_locked';
    public const TRIED = '_ws_tried';

    public function __construct(
        private readonly CodeTries $tries,
        private readonly Confirm $confirm,
        private readonly TokenStorageInterface $tokens,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            TwoFactorAuthenticationEvents::ATTEMPT => 'onAttempt',
            TwoFactorAuthenticationEvents::FAILURE => 'onFailure',
            TwoFactorAuthenticationEvents::COMPLETE => 'onComplete',
            KernelEvents::RESPONSE => ['onResponse', 0],
        ];
    }

    private function member(TwoFactorAuthenticationEvent $e): ?Member
    {
        $m = $e->getToken()->getUser();

        return $m instanceof Member ? $m : null;
    }

    /** Exactly the value the two-factor bundle checks: first from the URL, then from the form. Otherwise the limit could be bypassed. */
    private static function counts(TwoFactorAuthenticationEvent $e): bool
    {
        $r = $e->getRequest();
        $code = $r->query->all()['code'] ?? $r->request->all()['code'] ?? '';

        return !\is_string($code) || CodeTries::guessable($code);
    }

    /** Counted before checking. While blocked nothing is checked, so even a correct code does not help */
    public function onAttempt(TwoFactorAuthenticationEvent $e): void
    {
        $m = $this->member($e);
        if (null !== $m && self::counts($e) && !$this->tries->take($m)) {
            $e->getRequest()->attributes->set(self::LOCKED, true);
            throw new CustomUserMessageAuthenticationException('auth.codes_many');
        }
    }

    public function onFailure(TwoFactorAuthenticationEvent $e): void
    {
        $m = $this->member($e);
        if (null !== $m && self::counts($e) && $this->tries->used($m)) {
            $e->getRequest()->attributes->set(self::LOCKED, true);
        }
    }

    public function onComplete(TwoFactorAuthenticationEvent $e): void
    {
        if (null !== $m = $this->member($e)) {
            if ($this->tries->reset($m)) {
                $e->getRequest()->getSession()->set(self::TRIED, true);
            }
            $this->confirm->mark($m, $e->getRequest());
        }
    }

    public function onResponse(ResponseEvent $e): void
    {
        $r = $e->getRequest();
        if (!$r->attributes->get(self::LOCKED)) {
            return;
        }
        $this->tokens->setToken(null);
        if ($r->hasSession()) {
            $r->getSession()->invalidate();
        }
        $e->setResponse(new RedirectResponse('/login?locked=1'));
    }
}
