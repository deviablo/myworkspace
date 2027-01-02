<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Member;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\RequestStack;

/** Each app code is valid only once: whoever reads or intercepts it can no longer use it. */
#[AsDecorator('scheb_two_factor.security.totp_authenticator')]
final class SingleUseTotp implements TotpAuthenticatorInterface
{
    private const PERIOD = 30, LEEWAY = 15;

    public function __construct(private readonly TotpAuthenticatorInterface $inner, private readonly Connection $db, private readonly RequestStack $requests) {}

    public function checkCode(TwoFactorInterface $user, string $code): bool
    {
        $code = (string) preg_replace('/\s+/', '', $code);
        if (!$this->inner->checkCode($user, $code)) {
            return false;
        }
        if (!$user instanceof Member || null === $user->getId()) {
            return true;
        }
        $secret = $user->getTotpAuthenticationConfiguration()?->getSecret() ?? '';
        if ('' === $secret) {
            return false;
        }
        $totp = TOTP::createFromSecret($secret);
        $now = time();
        foreach (array_unique([intdiv($now - self::LEEWAY, self::PERIOD), intdiv($now, self::PERIOD), intdiv($now + self::LEEWAY, self::PERIOD)]) as $step) {
            if (hash_equals($totp->at($step * self::PERIOD), $code)) {
                return 1 === (int) $this->db->executeStatement('UPDATE members SET totp_step = ? WHERE id = ? AND totp_step < ?', [$step, $user->getId(), $step]);
            }
        }

        return false;
    }

    public function getQRContent(TwoFactorInterface $user): string
    {
        $r = $this->requests->getMainRequest();

        return $this->inner->getQRContent($user).(null === $r ? '' : '&image='.rawurlencode($r->getSchemeAndHttpHost().'/app-symbol/apple-180.png'));
    }

    public function generateSecret(): string { return $this->inner->generateSecret(); }
}
