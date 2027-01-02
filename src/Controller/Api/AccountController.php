<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Language\Languages;
use App\Security\Devices;
use App\Service\Access;
use App\Service\Agent;
use App\Service\Audit;
use App\Service\Codes;
use App\Service\Confirm;
use App\Service\Qr;
use App\Push\PushDevices;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Passkey;
use App\Entity\WorkspaceSettings;
use App\Security\Passkey\PasskeyService;

#[Route('/api/account')]
final class AccountController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Audit $audit, private readonly PushDevices $push, private readonly Access $access, #[Autowire(service: 'limiter.password')] private readonly RateLimiterFactory $limiter) {}

    #[Route('', methods: ['GET'])]
    public function show(Request $req, Devices $devices, Agent $agent): JsonResponse
    {
        $me = $this->me();
        $current = $req->hasSession() ? $req->getSession()->getId() : '';
        $sessions = array_map(fn (MemberSession $s) => [
            'id' => $s->getSessionId() === $current ? 'current' : Devices::key($s),
            'device' => $agent->label($s->getAgent()), 'mobile' => Agent::mobile($s->getAgent()),
            'current' => $s->getSessionId() === $current, 'remember' => $s->isRemember(),
            'lastSeen' => $s->getLastSeen()->format(DATE_ATOM), 'since' => $s->getCreatedAt()->format(DATE_ATOM),
        ], $devices->of($me, $current));
        // The session may have expired while notifications still arrive: it must be possible to end those too
        $known = array_map(static fn (MemberSession $s) => $s->getSessionId(), $this->em->getRepository(MemberSession::class)->findBy(['member' => $me]));
        foreach ($this->push->of($me) as $d) {
            if (!\in_array($d->getSession(), $known, true) && $d->getSession() !== $current) {
                $sessions[] = ['id' => $d->key(), 'device' => $agent->label($d->getAgent()), 'mobile' => Agent::mobile($d->getAgent()), 'current' => false, 'remember' => false, 'push' => true, 'lastSeen' => $d->getLastSeen()->format(DATE_ATOM), 'since' => $d->getLastSeen()->format(DATE_ATOM)];
            }
        }
        usort($sessions, static fn ($a, $b) => $b['current'] <=> $a['current']);

        return new JsonResponse([
            'login' => $me->getLogin(), 'name' => $me->getName(),
            'passwordAt' => $me->getPasswordAt()?->format(DATE_ATOM), 'totp' => $me->hasTotp(), 'backupCodes' => $me->countBackupCodes(),
            'sessions' => $sessions, 'maxDevices' => MemberSession::MAX, 'signature' => \App\Mail\Signature::html($me->getSignature()),
        ]);
    }


    #[Route('/confirm', methods: ['GET'])]
    public function askConfirm(Request $req, Confirm $confirm): JsonResponse
    {
        $o = $confirm->options($this->me(), $req);

        return new JsonResponse(['valid' => $confirm->valid($this->me(), $req), 'code' => $this->me()->hasTotp(), 'passkey' => null === $o ? null : json_decode($o, true)]);
    }

    #[Route('/confirm', methods: ['POST'])]
    public function confirm(Request $req, Confirm $confirm): JsonResponse
    {
        $b = $this->body($req);
        try {
            $confirm->check($this->me(), $req, self::str($b['code'] ?? ''), \is_array($b['passkey'] ?? null) ? (string) json_encode($b['passkey']) : '');
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/language', methods: ['PUT'])]
    public function language(Request $req): JsonResponse
    {
        $l = $this->body($req)['language'] ?? null;
        if (!Languages::valid($l)) {
            return $this->fail('api.bad_language');
        }
        $this->me()->setLanguage($l);
        $this->em->flush();
        $res = new JsonResponse(['ok' => true]);
        $res->headers->setCookie(Languages::remember($l));

        return $res;
    }

    #[Route('/password', methods: ['POST'])]
    public function password(Request $req, UserPasswordHasherInterface $hasher): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($req);
        if (null !== $no = $this->wrongPassword(self::str($b['current'] ?? ''), $hasher)) {
            return $no;
        }
        $new = self::str($b['new'] ?? '');
        if (mb_strlen($new) < 12) {
            return $this->fail('account.short_password');
        }
        $me->setPassword($hasher->hashPassword($me, $new));
        $this->em->flush();
        $this->access->dropOthers($me, $req);
        $this->audit->log($me, 'password_changed');

        return new JsonResponse(['ok' => true]);
    }

    /** The old secret stays valid until the first code from the new one is correct. */
    #[Route('/totp', methods: ['POST'])]
    public function totp(Request $req, UserPasswordHasherInterface $hasher, TotpAuthenticatorInterface $totp): JsonResponse
    {
        if (null !== $no = $this->unsure($req)) {
            return $no;
        }
        $me = $this->me();
        if (null !== $no = $this->wrongPassword(self::str($this->body($req)['password'] ?? ''), $hasher)) {
            return $no;
        }
        $secret = $totp->generateSecret();
        $req->getSession()->set('totp_new', $secret);

        return new JsonResponse(['qr' => Qr::svg($totp->getQRContent(self::with($me, $secret))), 'secret' => trim(chunk_split($secret, 4, ' '))]);
    }

    #[Route('/totp', methods: ['PUT'])]
    public function confirmTotp(Request $req, TotpAuthenticatorInterface $totp): JsonResponse
    {
        $me = $this->me();
        $secret = $req->getSession()->get('totp_new');
        if (!\is_string($secret) || !$totp->checkCode(self::with($me, $secret), (string) preg_replace('/\D/', '', self::str($this->body($req)['code'] ?? '')))) {
            return $this->fail('account.wrong_code');
        }
        $req->getSession()->remove('totp_new');
        $me->setTotpSecret($secret);
        $this->em->flush();
        $this->access->dropOthers($me, $req);
        $this->audit->log($me, 'totp_changed');

        return new JsonResponse(['ok' => true]);
    }

    /** Throttled, so the password cannot be guessed from a signed-in session either */
    private function wrongPassword(string $given, UserPasswordHasherInterface $hasher): ?JsonResponse
    {
        $me = $this->me();
        $l = $this->limiter->create((string) $me->getId());
        if (!$l->consume(1)->isAccepted()) {
            return $this->fail('account.many_passwords');
        }
        if (!$hasher->isPasswordValid($me, $given)) {
            $this->audit->log($me, 'password_wrong');

            return $this->fail('account.wrong_password');
        }
        $l->reset();

        return null;
    }

    private static function with(Member $me, string $secret): Member
    {
        $x = new Member($me->getName(), $me->getLogin(), $me->getColor());
        $x->setTotpSecret($secret);

        return $x;
    }

    #[Route('/backup-codes', methods: ['POST'])]
    public function backupCodes(Request $req): JsonResponse
    {
        if (null !== $no = $this->unsure($req)) {
            return $no;
        }
        $me = $this->me();
        $codes = Codes::backupCodes();
        $me->setBackupCodes($codes);
        $this->em->flush();
        $this->audit->log($me, 'backup_codes_renewed');

        return new JsonResponse(['codes' => $codes]);
    }

    #[Route('/sessions/{id}', methods: ['DELETE'], requirements: ['id' => '[a-f0-9]{16}'])]
    public function logoutOne(string $id, Devices $devices): JsonResponse
    {
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $this->me()]) as $s) {
            if (Devices::key($s) === $id) {
                $devices->end($s);
            }
        }
        $this->em->flush();
        foreach ($this->push->of($this->me()) as $d) {
            if ($d->key() === $id) {
                $this->push->remove($d);
            }
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/sessions', methods: ['DELETE'])]
    public function logoutOthers(Request $req): JsonResponse
    {
        $me = $this->me();
        $this->access->dropOthers($me, $req);
        $this->audit->log($me, 'logout_everywhere');

        return new JsonResponse(['ok' => true]);
    }


    #[Route('/passkeys', methods: ['GET'])]
    public function passkeys(): JsonResponse
    {
        return new JsonResponse(array_map(static fn (Passkey $p) => ['id' => $p->getId(), 'name' => $p->getName(), 'created' => $p->getCreatedAt()->format(DATE_ATOM), 'used' => $p->getLastUsedAt()?->format(DATE_ATOM)], $this->me()->getPasskeys()));
    }

    #[Route('/passkeys/options', methods: ['POST'])]
    public function passkeyOptions(Request $req, PasskeyService $passkeys): JsonResponse
    {
        if (null !== $no = $this->unsure($req)) {
            return $no;
        }
        $ws = $this->em->find(WorkspaceSettings::class, 1);

        return new JsonResponse($passkeys->creationOptions($this->me(), $req, $ws?->getName() ?? WorkspaceSettings::NAME), json: true);
    }

    #[Route('/passkeys', methods: ['POST'])]
    public function addPasskey(Request $req, PasskeyService $passkeys): JsonResponse
    {
        if (null !== $no = $this->unsure($req)) {
            return $no;
        }
        $b = $this->body($req);
        try {
            $p = $passkeys->register($this->me(), $req, (string) json_encode($b['response'] ?? null), self::str($b['name'] ?? ''));
        } catch (\Throwable) {
            return $this->fail('account.passkey_failed');
        }
        $this->audit->log($this->me(), 'passkey_added', $p->getName());

        return new JsonResponse(['id' => $p->getId()]);
    }

    #[Route('/passkeys/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function removePasskey(int $id, Request $req): JsonResponse
    {
        if (null !== $no = $this->unsure($req)) {
            return $no;
        }
        $me = $this->me();
        $p = $this->em->getRepository(Passkey::class)->findOneBy(['id' => $id, 'member' => $me]) ?? throw $this->createNotFoundException();
        // Without an app code, at least one passkey must remain
        if (!$me->hasTotp() && 1 >= $this->em->getRepository(Passkey::class)->count(['member' => $me])) {
            return $this->fail('account.last_factor');
        }
        $this->em->remove($p);
        $this->em->flush();
        $this->access->dropOthers($me, $req);
        $this->audit->log($me, 'passkey_removed', $p->getName());

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/qr', methods: ['GET'])]
    public function qr(Request $req): JsonResponse { return new JsonResponse(['svg' => Qr::svg($req->getSchemeAndHttpHost().'/'), 'url' => $req->getSchemeAndHttpHost()]); }
}
