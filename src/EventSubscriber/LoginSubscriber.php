<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Service\Audit;
use App\Service\Logins;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final class LoginSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Audit $audit, private readonly UserPasswordHasherInterface $hasher) {}

    public static function getSubscribedEvents(): array
    {
        return [
            TwoFactorAuthenticationEvents::COMPLETE => 'onComplete',
            TwoFactorAuthenticationEvents::FAILURE => 'onCodeFailure',
            LoginFailureEvent::class => 'onFailure',
        ];
    }

    public function onComplete(TwoFactorAuthenticationEvent $e): void
    {
        $u = $e->getToken()->getUser();
        if ($u instanceof Member) {
            $this->audit->log($u, 'login');
        }
    }

    public function onCodeFailure(TwoFactorAuthenticationEvent $e): void
    {
        $u = $e->getToken()->getUser();
        $this->audit->log($u instanceof Member ? $u : null, 'login_code_failed', '');
    }

    public function onFailure(LoginFailureEvent $e): void
    {
        if ($e->getAuthenticator() instanceof \Scheb\TwoFactorBundle\Security\Http\Authenticator\TwoFactorAuthenticator) {
            return;
        }
        // Unknown name: compute as long as for a known one, otherwise the timing reveals who exists
        for ($x = $e->getException(); null !== $x; $x = $x->getPrevious()) {
            if ($x instanceof UserNotFoundException) {
                $this->hasher->hashPassword(new Member('', '', ''), 'x');
                break;
            }
        }
        // Only what can be a login name: some people type their password into the wrong field
        $name = Logins::plain((string) $e->getRequest()->request->get('login', ''));
        $this->audit->log(null, 'login_failed', Logins::valid($name) ? $name : '');
    }
}
