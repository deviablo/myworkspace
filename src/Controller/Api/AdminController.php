<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Holidays;
use App\Entity\Invitation;
use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Service\Access;
use App\Service\Audit;
use App\Service\Backup;
use App\Service\Codes;
use App\Service\Leaving;
use App\Service\Logins;
use App\Service\Team;
use App\Tasks\Clock;
use Doctrine\DBAL\Connection;
use App\Mail\Signature;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/admin')]
final class AdminController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db, private readonly Audit $audit, private readonly Logins $logins, private readonly Access $access) {}

    #[Route('/workspace', methods: ['GET'])]
    public function workspace(): JsonResponse
    {
        /** @var Team $team */
        $team = $this->container->get(Team::class);
        $ws = $this->settings();
        $members = $this->em->getRepository(Member::class)->findBy([], ['id' => 'ASC']);
        $invites = $this->openInvitations();

        return new JsonResponse([
            'accent' => $ws->getAccent(), 'accents' => \App\Service\Theme::PRESETS, 'themeCss' => \App\Service\Theme::css($ws->getAccent()), 'icons' => \App\Service\AppIcon::all($ws->getAccent()), 'favicon' => \App\Service\AppIcon::favicon($ws->getAccent()), 'holidayState' => $ws->getHolidayState(), 'holidays' => $this->nextHolidays($ws->getHolidayState()), 'language' => $ws->getLanguage(),
            'states' => WorkspaceSettings::STATES, 'colors' => Member::COLORS, 'maxPeople' => Member::MAX_PEOPLE, 'single' => $team->isSingle(),
            'lastOther' => $team->shrinksToOne(), 'shrinkInvitation' => $team->shrinkQuestion(null, $this->me()),
            'shrinkMembers' => (object) array_filter(array_combine(array_map(static fn (Member $m) => (string) $m->getId(), $members), array_map(fn (Member $m) => $team->shrinkQuestion($m, $this->me()), $members))),
            'members' => array_map(fn (Member $m) => $this->memberJson($m) + ['signature' => Signature::html($m->getSignature())], $members),
            'invitations' => array_map(static fn (Invitation $i) => ['id' => $i->getId(), 'name' => $i->getName(), 'first' => explode(' ', $i->getName())[0], 'login' => $i->getLogin(), 'role' => $i->getRole(), 'signature' => Signature::html($i->getSignature()), 'color' => $i->getColor(), 'expiresAt' => $i->getExpiresAt()->format(DATE_ATOM), 'expired' => $i->isExpired()], $invites),
        ]);
    }

    #[Route('/settings', methods: ['PUT'])]
    public function settingsUpdate(Request $req): JsonResponse
    {
        $b = $this->body($req);
        $ws = $this->settings();
        if (\array_key_exists('holidayState', $b)) {
            try {
                $ws->setHolidayState(self::str($b['holidayState']));
            } catch (\InvalidArgumentException $e) {
                return $this->fail($e->getMessage());
            }
        }
        if (isset($b['accent'])) {
            if (!\App\Service\Theme::valid(strtolower(self::str($b['accent'])))) {
                return $this->fail('admin.bad_color');
            }
            $ws->setAccent(self::str($b['accent']));
        }
        if (isset($b['language'])) {
            if (!\App\Language\Languages::valid($b['language'])) {
                return $this->fail('api.bad_language');
            }
            $ws->setLanguage($b['language']);
        }
        $this->em->flush();
        foreach (['accent', 'holidayState', 'language'] as $k) {
            if (isset($b[$k])) {
                $this->audit->log($this->me(), 'workspace_settings', $k);
            }
        }

        return $this->workspace();
    }

    #[Route('/login', methods: ['GET'])]
    public function suggestLogin(Request $req): JsonResponse
    {
        return new JsonResponse(['login' => $this->logins->suggest(self::str($req->query->get('name')))]);
    }

    #[Route('/invitations', methods: ['POST'])]
    public function invite(Request $req): JsonResponse { return $this->access->alone(fn () => $this->doInvite($req)); }

    private function doInvite(Request $req): JsonResponse
    {
        $b = $this->body($req);
        if ('admin' === ($b['role'] ?? '') && null !== $no = $this->unsure($req)) {
            return $no;
        }
        $name = mb_substr(trim(self::str($b['name'] ?? '')), 0, 80);
        if ('' === $name) {
            return $this->fail('admin.no_name');
        }
        $login = Logins::plain(self::str($b['login'] ?? '')) ?: $this->logins->suggest($name);
        if (null !== $bad = $this->badLogin($login)) {
            return $bad;
        }
        $invites = $this->openInvitations();
        $members = $this->em->getRepository(Member::class)->findAll();
        if (\count($members) + \count($invites) >= Member::MAX_PEOPLE) {
            return $this->fail('admin.full');
        }
        $used = array_map(static fn (Member|Invitation $x) => $x->getColor(), [...$members, ...$invites]);
        $color = array_values(array_diff(Member::COLORS, $used))[0] ?? Member::COLORS[0];
        $token = Codes::token();
        $inv = new Invitation($name, $login, $color, 'admin' === ($b['role'] ?? '') ? Member::ROLE_ADMIN : Member::ROLE_USER, $token);
        $inv->setInviter($this->me()->getFirstName());
        $this->em->persist($inv);
        $this->em->flush();
        $this->audit->log($this->me(), 'invitation_created', $name);

        return new JsonResponse(['id' => $inv->getId(), 'login' => $login, 'link' => $req->getSchemeAndHttpHost().'/invite/'.$token, 'expiresAt' => $inv->getExpiresAt()->format(DATE_ATOM)]);
    }

    #[Route('/invitations/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function updateInvitation(int $id, Request $req): JsonResponse
    {
        $inv = $this->invitation($id);
        $b = $this->body($req);
        if ('admin' === ($b['role'] ?? '') && Member::ROLE_ADMIN !== $inv->getRole() && null !== $no = $this->unsure($req)) {
            return $no;
        }
        if (null !== $bad = $this->person($inv, $b)) {
            return $bad;
        }
        if (isset($b['role'])) {
            $inv->setRole('admin' === $b['role'] ? Member::ROLE_ADMIN : Member::ROLE_USER);
        }
        $this->em->flush();

        return new JsonResponse(['id' => $inv->getId(), 'login' => $inv->getLogin(), 'signature' => Signature::html($inv->getSignature())]);
    }

    #[Route('/invitations/{id}/link', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function renewInvitation(int $id, Request $req): JsonResponse
    {
        $inv = $this->invitation($id);
        if (Member::ROLE_ADMIN === $inv->getRole() && null !== $no = $this->unsure($req)) {
            return $no;
        }
        $token = Codes::token();
        $inv->renew($token);
        $this->em->flush();
        $this->audit->log($this->me(), 'invitation_created', $inv->getName());

        return new JsonResponse(['login' => $inv->getLogin(), 'link' => $req->getSchemeAndHttpHost().'/invite/'.$token, 'expiresAt' => $inv->getExpiresAt()->format(DATE_ATOM)]);
    }

    #[Route('/invitations/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function uninvite(int $id, Request $req, Team $team): JsonResponse
    {
        $inv = $this->em->find(Invitation::class, $id);
        if ($inv && null === $inv->getResetFor()) {
            if (null !== ($ask = $this->askShrink($team, null, $req))) {
                return $ask;
            }
        }
        if ($inv) {
            $this->em->remove($inv);
            $this->em->flush();
            $this->audit->log($this->me(), 'invitation_removed', $inv->getName());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/members/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $req): JsonResponse { return $this->access->alone(fn () => $this->doUpdate($id, $req)); }

    private function doUpdate(int $id, Request $req): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        $b = $this->body($req);
        $role = isset($b['role']) ? ('admin' === $b['role'] ? Member::ROLE_ADMIN : Member::ROLE_USER) : $m->getRole();
        if (Member::ROLE_USER === $role && $m->isAdmin() && !$this->access->adminBesides($m)) {
            return $this->fail('admin.only_admin', 422, ['%name%' => $m->getFirstName()]);
        }
        if (Member::ROLE_ADMIN === $role && !$m->isAdmin() && null !== $no = $this->unsure($req)) {
            return $no;
        }
        $was = $m->getLogin();
        if (null !== $bad = $this->person($m, $b)) {
            return $bad;
        }
        $m->setRole($role);
        $this->em->flush();
        if ($was !== $m->getLogin()) {
            // Remember-me tokens are tied to the login name: others sign in again with the new one, I stay signed in
            $this->db->executeStatement('DELETE FROM rememberme_token WHERE username = ?', [$was]);
        }
        $this->audit->log($this->me(), ['signature'] === array_keys($b) ? 'signature_updated' : 'member_updated', $m->getName());

        return new JsonResponse($this->memberJson($m) + ['signature' => Signature::html($m->getSignature())]);
    }

    /**
     * @param array<string, mixed> $b
     */
    private function person(Member|Invitation $p, array $b): ?JsonResponse
    {
        if (isset($b['login'])) {
            $login = Logins::plain(self::str($b['login']));
            if (null !== $bad = $this->badLogin($login, $p)) {
                return $bad;
            }
            $p->setLogin($login);
        }
        if (isset($b['name']) && '' !== $name = trim(self::str($b['name']))) {
            $p->setName(mb_substr($name, 0, 80));
        }
        if (isset($b['color']) && \in_array($b['color'], Member::COLORS, true) && $b['color'] !== $p->getColor()) {
            foreach ([...$this->em->getRepository(Member::class)->findBy(['color' => $b['color']]), ...array_filter($this->openInvitations(), static fn (Invitation $i) => $i->getColor() === $b['color'])] as $other) {
                $other->setColor($p->getColor());
            }
            $p->setColor($b['color']);
        }
        if (isset($b['signature'])) {
            try {
                $p->setSignature(Signature::clean(self::str($b['signature'])));
            } catch (\InvalidArgumentException $e) {
                return $this->fail($e->getMessage());
            }
        }

        return null;
    }

    private function badLogin(string $login, Member|Invitation|null $self = null): ?JsonResponse
    {
        return match (true) {
            !Logins::valid($login) => $this->fail('admin.bad_login'),
            $this->logins->taken($login, $self) => $this->fail('admin.login_taken', 422, ['%login%' => $login]),
            default => null,
        };
    }

    /** @return list<Invitation> without reset links */
    private function openInvitations(): array { return $this->em->getRepository(Invitation::class)->findBy(['resetFor' => null], ['id' => 'ASC']); }

    private function invitation(int $id): Invitation { return $this->em->getRepository(Invitation::class)->findOneBy(['id' => $id, 'resetFor' => null]) ?? throw $this->createNotFoundException(); }

    #[Route('/members/{id}/reset', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function reset(int $id, Request $req): JsonResponse { return $this->access->alone(fn () => $this->doReset($id, $req)); }

    private function doReset(int $id, Request $req): JsonResponse
    {
        if (null !== $no = $this->unsure($req)) {
            return $no;
        }
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        // The link could get lost, and then nobody could reach the administration any more
        if ($m->isAdmin() && !$this->access->adminBesides($m)) {
            return $this->fail('admin.only_admin', 422, ['%name%' => $m->getFirstName()]);
        }
        $token = $this->access->reset($m);
        $this->audit->log($this->me(), 'access_reset', $m->getName());

        return new JsonResponse(['link' => $req->getSchemeAndHttpHost().'/invite/'.$token]);
    }

    #[Route('/members/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function remove(int $id, Request $req, Team $team, Leaving $leaving): JsonResponse { return $this->access->alone(fn () => $this->doRemove($id, $req, $team, $leaving)); }

    private function doRemove(int $id, Request $req, Team $team, Leaving $leaving): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        if ($m->isAdmin() && !$this->access->adminBesides($m)) {
            return $this->fail('admin.only_admin', 422, ['%name%' => $m->getFirstName()]);
        }
        if ($m === $this->me()) {
            return $this->fail('admin.not_self');
        }
        if (null !== ($ask = $this->askShrink($team, $m, $req))) {
            return $ask;
        }
        $heir = $this->em->find(Member::class, $req->query->getInt('takeover'));
        $name = $m->getName();
        $leaving->hand($m, null === $heir || $heir === $m ? $this->me() : $heir, $req->getSchemeAndHttpHost());
        $this->access->drop($m);
        $leaving->remove($m);
        $this->audit->log($this->me(), 'member_removed', $name);

        return new JsonResponse(['ok' => true]);
    }

    /** Private ones do not count, they are cancelled. */
    #[Route('/members/{id}/shared-events', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function sharedEventCount(int $id, Leaving $leaving): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();

        return new JsonResponse(['count' => \count($leaving->handed($m)), 'cancelled' => $leaving->cancelled($m)]);
    }

    #[Route('/status', methods: ['GET'])]
    public function status(Request $req, Backup $backup, \App\Service\Sealed $sealed, InstallState $state, \Symfony\Component\HttpKernel\KernelInterface $kernel): JsonResponse
    {
        $ws = $this->settings();
        $last = $backup->store->list()[0] ?? null;
        $dbSize = (int) $this->db->fetchOne('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()');

        return new JsonResponse([
            'cron' => $ws->getLastCronRun()?->format(DATE_ATOM),
            'backup' => $last['at'] ?? null, 'backupFailed' => null === $backup->failed() ? null : $this->say($backup->failed()['why']),
            'https' => $req->isSecure(),
            'diskFree' => \App\System\Host::free($state->paths->data), 'diskTotal' => \App\System\Host::total($state->paths->data) ?: null,
            'dbSize' => $dbSize,
            // The browser checks for itself whether it can read any of these
            'level' => !$sealed->choice() ? '' : ($sealed->high() ? 'high' : 'normal'), 'folder' => $sealed->folder(), 'open' => $sealed->open(), 'probes' => $sealed->urls(), 'mark' => $sealed::MARK,
            'cronUrl' => $req->getSchemeAndHttpHost().'/cron/'.$state->cronSecret(),
            'version' => $kernel instanceof \App\Kernel ? \App\System\Paths::label($kernel->version()) : '',
        ]);
    }

    /** If anything is shared, it must be decided first whether it is taken over or deleted. */
    private function askShrink(Team $team, ?Member $gone, Request $req): ?JsonResponse
    {
        if (!$team->shrinksToOne()) {
            return null;
        }
        $choice = (string) $req->query->get('shared', '');
        $question = $team->shrinkQuestion($gone, $this->me());
        if (null !== $question && !\in_array($choice, [Team::KEEP, Team::DELETE], true)) {
            return new JsonResponse(['error' => $this->say('admin.shrink'), 'shrink' => $question], 409);
        }
        $team->shrink($gone, $this->me(), Team::DELETE === $choice ? Team::DELETE : Team::KEEP);

        return null;
    }

    /** @return list<array{day: string, key: string}> the next five */
    private function nextHolidays(string $state): array
    {
        $today = Clock::today();
        $out = [];
        for ($y = (int) $today->format('Y'); \count($out) < 5; ++$y) {
            foreach (Holidays::forYear($y, $state) as $day => $key) {
                if ($day >= $today->format('Y-m-d') && \count($out) < 5) {
                    $out[] = ['day' => $day, 'key' => $key];
                }
            }
        }

        return $out;
    }

    private function settings(): WorkspaceSettings
    {
        return $this->em->find(WorkspaceSettings::class, 1) ?? throw $this->createNotFoundException();
    }
}
