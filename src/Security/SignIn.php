<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Member;
use App\Service\Confirm;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class SignIn
{
    public function __construct(private readonly TokenStorageInterface $tokens, private readonly Confirm $confirm) {}

    public function now(Member $m, Request $r): void
    {
        $token = new PostAuthenticationToken($m, 'main', $m->getRoles());
        $r->getSession()->migrate(true);
        $r->getSession()->set('_security_main', serialize($token));
        $this->confirm->mark($m, $r);
        $this->tokens->setToken($token);
    }
}
