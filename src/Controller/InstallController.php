<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Install\Setup;
use App\Language\Languages;
use App\Security\SignIn;
use App\Service\Codes;
use App\Service\Logins;
use App\Service\Qr;
use App\Service\Sealed;
use App\Service\Theme;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One-time wizard, permanently locked afterwards. It belongs to the browser that starts it, which works only shortly after the upload.
 * Progress is stored with the data: whoever stops can continue in the same browser.
 */
#[Route('/install')]
final class InstallController extends AbstractController
{
    private const NEW = ['start', 'check', 'db', 'me', 'second', 'codes', 'look', 'auto', 'level', 'done'];
    private const RESTORE = ['start', 'check', 'db', 'file', 'auto', 'level', 'done'];
    private const BACK = ['check', 'db', 'me', 'second', 'look', 'file'];

    public function __construct(
        private readonly InstallState $state,
        private readonly Setup $setup,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TotpAuthenticatorInterface $totp,
        private readonly Sealed $sealed,
    ) {}

    #[Route('', name: 'install', methods: ['GET', 'POST'])]
    public function step(Request $req, EntityManagerInterface $em, SignIn $signIn): Response
    {
        if ($this->state->isInstalled()) {
            return $this->render('setup/closed.html.twig', [], new Response('', 404));
        }
        $s = $req->getSession();
        $x = $this->setup->read();
        $mine = $this->setup->mine($req);
        if (!$mine && $this->setup->taken()) {
            return $this->render('setup/closed.html.twig', ['taken' => true], new Response('', 403));
        }
        $flow = 'restore' === ($x['mode'] ?? '') ? self::RESTORE : self::NEW;
        $shown = array_values(array_diff($flow, ['start', 'done'], $this->sealed->choice() ? [] : ['level']));
        $step = $mine ? (string) ($x['step'] ?? 'check') : 'start';
        if (!\in_array($step, $flow, true)) {
            $step = 'check';
        }
        if ('check' === $step && ($x['locked'] ?? false) && !\in_array(false, array_column($this->setup->checks($req), 'ok'), true)) {
            $this->setup->write(['step' => $step = 'db']);
        }
        // The web server ignores the lock: the domain must point to "public" first, nothing secret is created before that
        if ($mine && ($x['must'] ?? false) && !$this->sealed->high()) {
            return $this->render('setup/step.html.twig', ['step' => 'level', 'must' => true, 'dot' => 'check', 'folder' => $this->sealed->folder(), 'flow' => $shown, 'back' => false, 'error' => $req->isMethod('POST') ? 'setup.level_wait' : null]);
        }
        if ('level' === $step && (!$this->sealed->choice() || $this->sealed->high())) {
            $this->setup->write(['step' => $step = 'done']);
        }
        $go = function (string $to): Response {
            $this->setup->write(['step' => $to]);

            return $this->redirectToRoute('install');
        };
        $post = $req->isMethod('POST') && $this->isCsrfTokenValid('setup', (string) $req->request->get('_token'));
        if ($post && $req->request->has('back') && \in_array($step, self::BACK, true)) {
            $to = $flow[(int) array_search($step, $flow, true) - 1];

            // With "locked" the check is skipped, so that going back must skip it as well
            return $go('check' === $to && ($x['locked'] ?? false) ? 'start' : $to);
        }
        $next = $flow[(int) array_search($step, $flow, true) + 1] ?? 'done';
        $error = null;
        $view = [];
        switch ($step) {
            case 'start':
                if ($post) {
                    $error = !$mine && $this->setup->late() ? 'setup.late' : null;
                    $mode = $req->request->has('restore') ? 'restore' : 'new';
                    // Back at the beginning: choose again between new and restoring
                    if (null === $error && $mine) {
                        $this->setup->write(['mode' => $mode]);

                        return $go('check');
                    }
                    if (null === $error) {
                        $r = $this->redirectToRoute('install');
                        $c = $this->setup->claim($req, $mode);
                        null === $c || $r->headers->setCookie($c);

                        return $r;
                    }
                }
                break;

            case 'check':
                $view['checks'] = $this->setup->checks($req);
                $view['ok'] = !\in_array(false, array_column($view['checks'], 'ok'), true);
                $view['probes'] = $this->setup->probes();
                if ($post && $view['ok']) {
                    $error = $this->setup->probed($req->request->all('probe'));
                    if (null === $error) {
                        return $go($next);
                    }
                }
                break;

            case 'db':
                $view['db'] = $x['form'] ?? ['host' => 'localhost', 'name' => '', 'user' => ''];
                if ($post) {
                    $view['db'] = ['host' => trim((string) $req->request->get('host')), 'name' => trim((string) $req->request->get('name')), 'user' => trim((string) $req->request->get('user'))];
                    $error = $this->setup->connect($view['db']['host'], $view['db']['name'], $view['db']['user'], (string) $req->request->get('pass'));
                    if (null === $error) {
                        $this->setup->write(['form' => $view['db']]);
                        return $go($next);
                    }
                }
                break;

            case 'file':
                break;

            case 'me':
                $view['me'] = ['name' => '', 'login' => ''];
                if ($post) {
                    $name = mb_substr(trim((string) $req->request->get('name')), 0, 80);
                    $login = Logins::plain((string) $req->request->get('login'));
                    $view['me'] = ['name' => $name, 'login' => $login];
                    $pw = (string) $req->request->get('password');
                    $error = match (true) {
                        '' === $name => 'admin.no_name',
                        !Logins::valid($login) => 'admin.bad_login',
                        mb_strlen($pw) < 12 => 'setup.password_short',
                        default => null,
                    };
                    if (null === $error) {
                        $ws = $em->find(WorkspaceSettings::class, 1) ?? new WorkspaceSettings();
                        $ws->setLanguage(Languages::wanted($req));
                        $em->persist($ws);
                        $m = $em->getRepository(Member::class)->findOneBy([]) ?? new Member($name, $login, Member::COLORS[0], Member::ROLE_ADMIN);
                        $m->setName($name);
                        $m->setLogin($login);
                        $m->setLanguage(Languages::wanted($req));
                        $m->setPassword($this->hasher->hashPassword($m, $pw));
                        $em->persist($m);
                        $em->flush();

                        return $go($next);
                    }
                }
                break;

            case 'second':
                $m = $this->member($em);
                if (!$s->has('install_totp')) {
                    $s->set('install_totp', $this->totp->generateSecret());
                }
                $m->setTotpSecret((string) $s->get('install_totp'));
                if ($post) {
                    if ($this->totp->checkCode($m, (string) preg_replace('/\D/', '', (string) $req->request->get('code')))) {
                        $em->flush();

                        return $go($next);
                    }
                    $error = 'account.wrong_code';
                }
                $view += ['uri' => $this->totp->getQRContent($m), 'qr' => Qr::svg($this->totp->getQRContent($m)), 'secret' => trim(chunk_split((string) $s->get('install_totp'), 4, ' '))];
                break;

            case 'codes':
                $m = $this->member($em);
                if (!$s->has('install_codes')) {
                    $s->set('install_codes', Codes::backupCodes());
                    $m->setBackupCodes($s->get('install_codes'));
                    $em->flush();
                }
                // They stay in the session until the end: going back must not make the saved ones worthless
                if ($post) {
                    $s->set('install_saved', true);

                    return $go($next);
                }
                $view['saved'] = $s->has('install_saved');
                $view['codes'] = $s->get('install_codes');
                break;

            case 'look':
                $ws = $em->find(WorkspaceSettings::class, 1) ?? throw $this->createNotFoundException();
                if ($post) {
                    $state = (string) $req->request->get('state');
                    $ws->setHolidayState(\in_array($state, WorkspaceSettings::STATES, true) ? $state : '');
                    $c = strtolower((string) $req->request->get('accent'));
                    if (Theme::valid($c)) {
                        $ws->setAccent($c);
                    }
                    $em->flush();

                    return $go($next);
                }
                $view += ['states' => WorkspaceSettings::STATES, 'state' => $ws->getHolidayState(), 'accents' => Theme::PRESETS, 'accent' => $ws->getAccent()];
                break;

            case 'auto':
                $view += ['cron' => $req->getSchemeAndHttpHost().'/cron/'.$this->state->cronSecret(), 'cronOk' => null !== $em->find(WorkspaceSettings::class, 1)?->getLastCronRun()];
                // "Later": until then the workspace works while someone has it open
                if ($post) {
                    return $go($next);
                }
                break;

            case 'level':
                $view += ['must' => false, 'folder' => $this->sealed->folder()];
                if ($post) {
                    if ('normal' === $req->request->get('level')) {
                        return $go($next);
                    }
                    $error = 'setup.level_wait';
                }
                break;

            case 'done':
                $view['restored'] = self::RESTORE === $flow;
                $view['high'] = $this->sealed->choice() && $this->sealed->high();
                if ($post) {
                    $m = $em->getRepository(Member::class)->findOneBy(['role' => Member::ROLE_ADMIN], ['id' => 'ASC']);
                    foreach (['install_totp', 'install_codes', 'install_saved'] as $k) {
                        $s->remove($k);
                    }
                    $this->setup->finish();
                    $r = $this->redirect($view['restored'] || null === $m ? '/login' : '/');
                    $r->headers->clearCookie(Setup::COOKIE);
                    if (!$view['restored'] && null !== $m) {
                        $signIn->now($m, $req);
                    }

                    return $r;
                }
                break;
        }

        return $this->render('setup/step.html.twig', $view + ['step' => $step, 'dot' => $step, 'flow' => $shown, 'back' => \in_array($step, self::BACK, true), 'error' => $error]);
    }

    #[Route('/cron-status', name: 'install_cron_status', methods: ['GET'])]
    public function cronStatus(Request $req, EntityManagerInterface $em): JsonResponse
    {
        return $this->allowed($req) ? new JsonResponse(['ok' => null !== $em->find(WorkspaceSettings::class, 1)?->getLastCronRun()]) : new JsonResponse(null, 404);
    }

    #[Route('/level-status', name: 'install_level_status', methods: ['GET'])]
    public function levelStatus(Request $req): JsonResponse { return $this->allowed($req) ? new JsonResponse(['ok' => $this->sealed->high()]) : new JsonResponse(null, 404); }

    #[Route('/upload/{id}', name: 'install_upload', methods: ['PUT'], requirements: ['id' => '[a-f0-9]{32}'])]
    public function upload(string $id, Request $req): JsonResponse
    {
        return $this->json_($req, fn (): array => ['at' => $this->setup->backup->receive($id, $req->query->getInt('at'), $req->getContent())]);
    }

    #[Route('/restore', name: 'install_restore', methods: ['POST'])]
    public function restore(Request $req): JsonResponse
    {
        // If the connection broke just as the server finished, the browser asks once more
        $x = $this->setup->read();
        if ($this->allowed($req) && 'restore' === ($x['mode'] ?? '') && \in_array($x['step'] ?? '', ['auto', 'level', 'done'], true)) {
            return new JsonResponse(['done' => true, 'part' => 1, 'phase' => 'done']);
        }
        $b = json_decode($req->getContent(), true);

        return $this->json_($req, function () use ($b): array {
            $r = $this->setup->restore(\is_array($b) && \is_string($b['upload'] ?? null) ? $b['upload'] : null, \is_array($b) && \is_string($b['password'] ?? null) ? $b['password'] : '');
            if ($r['done']) {
                $this->setup->write(['step' => 'auto']);
            }

            return $r;
        });
    }

    /** @param \Closure(): array<string, mixed> $do */
    private function json_(Request $req, \Closure $do): JsonResponse
    {
        if (!$this->allowed($req) || 'file' !== ($this->setup->read()['step'] ?? null) || !$this->isCsrfTokenValid('setup', (string) $req->headers->get('X-Setup'))) {
            return new JsonResponse(null, 404);
        }
        try {
            return new JsonResponse($do());
        } catch (\RuntimeException $e) {
            if (!preg_match('/^(?:backup|system)\.[a-z_]+$/D', $e->getMessage())) {
                throw $e;
            }

            return new JsonResponse(['error' => $this->container->get('translator')->trans($e->getMessage())], 422);
        }
    }

    private function allowed(Request $req): bool { return !$this->state->isInstalled() && $this->setup->mine($req); }

    private function member(EntityManagerInterface $em): Member { return $em->getRepository(Member::class)->findOneBy([]) ?? throw $this->createNotFoundException(); }

    /** @return array<string, string> */
    public static function getSubscribedServices(): array { return parent::getSubscribedServices() + ['translator' => \Symfony\Contracts\Translation\TranslatorInterface::class]; }
}
