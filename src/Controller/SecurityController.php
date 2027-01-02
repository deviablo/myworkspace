<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Security\Devices;
use App\Service\Agent;
use Doctrine\ORM\EntityManagerInterface;
use App\Security\Passkey\PasskeyService;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $utils, Request $req): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }
        $error = $utils->getLastAuthenticationError();

        return $this->render('auth/login.html.twig', [
            'last_username' => $utils->getLastUsername(),
            'error' => $error,
            'throttled' => $error instanceof TooManyLoginAttemptsAuthenticationException,
            'locked' => $req->query->has('locked'),
        ]);
    }

    #[Route('/login/passkey', name: 'passkey_login_options', methods: ['GET'])]
    public function passkeyOptions(TranslatorInterface $t, Request $r, TokenStorageInterface $tokens, PasskeyService $passkeys): Response
    {
        $token = $tokens->getToken();
        $m = $token instanceof TwoFactorTokenInterface ? $token->getUser() : null;
        if (!$m instanceof Member || [] === $m->getPasskeys()) {
            return new JsonResponse(['error' => $t->trans('auth.passkey_none')], 403);
        }

        return new JsonResponse($passkeys->requestOptions($m, $r), json: true);
    }

    #[Route('/login/devices', name: 'devices_full', methods: ['GET', 'POST'])]
    public function devicesFull(Request $req, Devices $devices, Agent $agent, EntityManagerInterface $em): Response
    {
        $me = $this->getUser();
        if (!$me instanceof Member) {
            return $this->redirectToRoute('app_login');
        }
        $list = $devices->of($me);
        if ($req->isMethod('POST') && $this->isCsrfTokenValid('devices', (string) $req->request->get('_token'))) {
            foreach ($list as $s) {
                if (Devices::key($s) === $req->request->get('device')) {
                    $devices->end($s);
                }
            }
            $em->flush();

            return $this->redirectToRoute('app_home');
        }
        if (\count($list) < MemberSession::MAX) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('auth/devices.html.twig', ['max' => MemberSession::MAX, 'devices' => array_map(fn (MemberSession $s) => [
            'key' => Devices::key($s), 'label' => $agent->label($s->getAgent()), 'lastSeen' => $s->getLastSeen(),
        ], $list)]);
    }

    /** POST only: otherwise an image or link in a mail could sign the person out */
    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('The firewall handles this.');
    }
}
