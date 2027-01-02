<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Member;
use App\Security\CodeTries;
use App\Security\Passkey\PasskeyService;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The "Is it you?" check before anything that would let someone settle in permanently or take everything: update, downloading and
 * restoring backups, new passkeys and backup codes, resetting access, new admins. Asks again for a passkey or app code.
 * Valid for ten minutes in this session, also right after a two-factor sign-in. Wrong codes count together with those of the sign-in.
 */
final class Confirm
{
    private const KEY = '_ws_confirmed', SECONDS = 600;

    public function __construct(
        private readonly TotpAuthenticatorInterface $totp,
        private readonly PasskeyService $passkeys,
        private readonly CodeTries $tries,
    ) {}

    public function options(Member $m, Request $r): ?string { return [] === $m->getPasskeys() ? null : $this->passkeys->requestOptions($m, $r); }

    public function check(Member $m, Request $r, string $code, string $passkey): void
    {
        if ('' !== $passkey) {
            $this->passkeys->verify($m, $r, $passkey) || throw new \RuntimeException('system.wrong_code');
        } else {
            // Every input counts here, backup codes are valid only for signing in
            $this->tries->take($m) || throw new \RuntimeException('system.locked');
            $m->hasTotp() && $this->totp->checkCode($m, (string) preg_replace('/\D/', '', $code)) || throw new \RuntimeException('system.wrong_code');
            $this->tries->reset($m);
        }
        $this->mark($m, $r);
    }

    public function mark(Member $m, Request $r): void { $r->getSession()->set(self::KEY, [$m->getId(), time()]); }

    public function valid(Member $m, Request $r): bool
    {
        $c = $r->getSession()->get(self::KEY);

        return \is_array($c) && $c[0] === $m->getId() && $c[1] > time() - self::SECONDS;
    }
}
