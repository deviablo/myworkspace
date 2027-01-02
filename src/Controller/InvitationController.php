<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Invitation;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Entity\WorkspaceSettings;
use App\Language\Languages;
use App\Security\Passkey\PasskeyService;
use App\Security\SignIn;
use App\Service\Access;
use App\Service\Audit;
use App\Service\Codes;
use App\Service\Qr;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Accept an invitation, or set up access again after a reset. The login name is already fixed.
 * The password becomes valid only once the second factor and backup codes exist: no sign-in is possible before that.
 */
final class InvitationController extends AbstractController
{
    /** Steps that are counted */
    private const FLOW = ['password', 'second', 'codes'];

    /** Seconds during which the last button leads in without signing in */
    private const OPEN = 900;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TotpAuthenticatorInterface $totp,
        private readonly PasskeyService $passkeys,
        private readonly Audit $audit,
        private readonly SignIn $signIn,
        private readonly Access $access,
    ) {}

    private function find(string $token): ?Invitation
    {
        $inv = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => Invitation::hash($token)]);

        return $inv instanceof Invitation && !$inv->isExpired() ? $inv : null;
    }

    #[Route('/invite/{token}/passkey', name: 'invitation_passkey', methods: ['POST'])]
    public function passkeyOptions(string $token, Request $req): Response
    {
        $inv = $this->find($token);
        $st = null === $inv ? null : $req->getSession()->get('invite_'.$inv->getId());
        $m = null !== $inv && \is_array($st) && 'second' === $st['step'] ? $inv->getResetFor() : null;
        if (null === $m) {
            return new JsonResponse(null, 403);
        }

        return new JsonResponse($this->passkeys->creationOptions($m, $req, $this->em->find(WorkspaceSettings::class, 1)?->getName() ?? WorkspaceSettings::NAME), json: true);
    }

    #[Route('/invite/{token}', name: 'invitation', requirements: ['token' => '[A-Za-z0-9_-]{20,64}'], methods: ['GET', 'POST'])]
    public function accept(string $token, Request $req): Response
    {
        $s = $req->getSession();
        $post = $req->isMethod('POST') && $this->isCsrfTokenValid('setup', (string) $req->request->get('_token'));
        $done = $s->get('invite_done');
        $m = \is_array($done) && $done[2] > time() - self::OPEN && hash_equals($done[0], Invitation::hash($token)) ? $this->em->find(Member::class, $done[1]) : null;
        if (null !== $m && hash_equals($done[3], $m->proof())) {
            if ($post) {
                $s->remove('invite_done');
                if ($done[4] ?? false) {
                    $m->setLanguage(Languages::wanted($req));
                    $this->em->flush();
                }
                $this->signIn->now($m, $req);

                return $this->redirect('/');
            }

            return $this->page('done', []);
        }
        $inv = $this->find($token);
        if (null === $inv) {
            return $this->render('setup/invite.html.twig', ['gone' => true], new Response('', 410));
        }
        $key = 'invite_'.$inv->getId();
        $st = $s->get($key, ['step' => 'hello', 'fresh' => null === $inv->getResetFor()]);
        $go = function (string $to, array $x = []) use ($s, $key, $st, $token): Response {
            $s->set($key, ['step' => $to] + $x + $st);

            return $this->redirectToRoute('invitation', ['token' => $token]);
        };
        $m = $inv->getResetFor();
        $error = null;
        $view = [];
        if (\in_array($st['step'], ['second', 'codes'], true) && null === $m) {
            $st['step'] = 'hello';
        }
        switch ($st['step']) {
            case 'hello':
                if ($post) {
                    return $go('password');
                }
                $view += ['first' => $inv->getFirstName(), 'color' => $m?->getColor() ?? $inv->getColor(), 'reset' => !$st['fresh'], 'inviter' => $inv->getInviter()];
                break;

            case 'password':
                $login = $m?->getLogin() ?? $inv->getLogin();
                if ($post) {
                    $pw = (string) $req->request->get('password');
                    // One after the other, otherwise two at once could take the last place
                    $error = mb_strlen($pw) < 12 ? 'setup.password_short' : $this->access->alone(fn () => $this->join($inv, $m, $login, $req));
                    if (null === $error) {
                        $m = $inv->getResetFor();

                        return $go('second', ['hash' => $this->hasher->hashPassword($m, $pw)]);
                    }
                }
                $view['login'] = $login;
                break;

            case 'second':
                $secret = (string) ($st['totp'] ?? '');
                if ('' === $secret) {
                    $secret = $this->totp->generateSecret();
                    $st['totp'] = $secret;
                    $s->set($key, $st);
                }
                $m->setTotpSecret($secret);
                if ($post && '' !== $answer = (string) $req->request->get('passkey')) {
                    $m->setTotpSecret(null);
                    try {
                        $key2 = $this->passkeys->register($m, $req, $answer, 'Passkey');

                        return $go('codes', ['totp' => null, 'passkey' => $key2->getId()]);
                    } catch (\Throwable) {
                        $error = 'account.passkey_failed';
                        $m->setTotpSecret($secret);
                    }
                } elseif ($post) {
                    if ($this->totp->checkCode($m, (string) preg_replace('/\D/', '', (string) $req->request->get('code')))) {
                        return $go('codes');
                    }
                    $error = 'account.wrong_code';
                }
                $view += ['uri' => $this->totp->getQRContent($m), 'qr' => Qr::svg($this->totp->getQRContent($m)), 'secret' => trim(chunk_split($secret, 4, ' '))];
                break;

            case 'codes':
                if (!isset($st['codes'])) {
                    $st['codes'] = Codes::backupCodes();
                    $s->set($key, $st);
                }
                if ($post && isset($st['hash'])) {
                    $m->setPassword($st['hash']);
                    // Someone who switched the language on the way wants it in the workspace too
                    if ($st['fresh']) {
                        $m->setLanguage(Languages::wanted($req));
                    }
                    // No unknown passkey stays behind from an earlier attempt with the same link
                    foreach ($m->getPasskeys() as $p) {
                        if (null !== ($st['totp'] ?? null) || $p->getId() !== ($st['passkey'] ?? null)) {
                            $this->em->remove($p);
                        }
                    }
                    $m->setTotpSecret($st['totp'] ?? null);
                    $m->setBackupCodes($st['codes']);
                    $this->em->remove($inv);
                    $this->em->flush();
                    $this->audit->log($m, $st['fresh'] ? 'invitation_accepted' : 'access_reset_done', $m->getName());
                    $s->remove($key);
                    $s->migrate(true);
                    $s->set('invite_done', [Invitation::hash($token), $m->getId(), time(), $m->proof(), $st['fresh']]);

                    return $this->redirectToRoute('invitation', ['token' => $token]);
                }
                $view['codes'] = $st['codes'];
                break;
        }

        return $this->page($st['step'], $view + ['error' => $error]);
    }

    private function join(Invitation $inv, ?Member $m, string $login, Request $req): ?string
    {
        if (null !== $m) {
            return null;
        }
        if ($this->em->getRepository(Member::class)->count([]) >= Member::MAX_PEOPLE) {
            return 'setup.full';
        }
        if (null !== $this->em->getRepository(Member::class)->findOneBy(['login' => $login])) {
            return 'admin.login_taken';
        }
        $m = new Member($inv->getName(), $login, $inv->getColor(), $inv->getRole());
        // No valid password until everything else is in place
        $m->setPassword('!');
        $m->setLanguage(Languages::wanted($req));
        $this->em->persist($m);
        $this->em->flush();
        $this->takeOver($inv, $m);
        $inv->setResetFor($m);
        $this->em->flush();

        return null;
    }

    /** @param array<string, mixed> $view */
    private function page(string $step, array $view): Response
    {
        return $this->render('setup/invite.html.twig', $view + ['step' => $step, 'flow' => self::FLOW]);
    }

    private function takeOver(Invitation $inv, Member $m): void
    {
        foreach ($this->em->getRepository(MailAccount::class)->findBy(['invitation' => $inv], ['id' => 'ASC']) as $pos => $a) {
            $a->assignTo($m);
            $a->setPosition($pos);
        }
        if ('' !== $inv->getSignature()) {
            $m->setSignature($inv->getSignature());
        }
        foreach ($inv->getSharedBoxes() as $boxId) {
            $box = $this->em->find(MailAccount::class, $boxId);
            if (null !== $box && $box->isShared()) {
                $this->em->persist(new SharedAccess($box, $m));
            }
        }
        $inv->setSharedBoxes([]);
    }
}
