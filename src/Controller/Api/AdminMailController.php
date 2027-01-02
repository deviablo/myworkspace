<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\Invitation;
use App\Entity\SharedAccess;
use App\Mail\MailService;
use App\Mail\Providers;
use App\Mail\Refused;
use App\Mail\Signature;
use App\Service\Audit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** The admin does not see accounts that users own or that were handed over to them. */
#[Route('/api/admin')]
final class AdminMailController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly Audit $audit) {}

    #[Route('/shared', methods: ['GET'])]
    public function shared(): JsonResponse
    {
        return new JsonResponse(array_map(fn (MailAccount $a) => $this->sharedJson($a), $this->em->getRepository(MailAccount::class)->findBy(['kind' => MailAccount::SHARED], ['id' => 'ASC'])));
    }

    /** @return array<string, mixed> */
    private function sharedJson(MailAccount $a): array
    {
        return ['id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'displayName' => $a->getDisplayName(), 'error' => null === $a->getError() ? null : $this->say($a->getError()), 'avatar' => $a->getAvatar(),
            'members' => array_map(static fn (Member $m) => $m->getId(), $this->mail->team($a)),
            'invited' => array_values(array_map(static fn (Invitation $i) => $i->getId(), array_filter($this->invitations(), static fn (Invitation $i) => \in_array($a->getId(), $i->getSharedBoxes(), true)))),
            'server' => ['imapHost' => $a->getImapHost(), 'imapPort' => $a->getImapPort(), 'imapSecurity' => $a->getImapSecurity(), 'smtpHost' => $a->getSmtpHost(), 'smtpPort' => $a->getSmtpPort(), 'smtpSecurity' => $a->getSmtpSecurity(), 'login' => $a->getLogin()]];
    }

    #[Route('/shared', methods: ['POST'])]
    public function createShared(Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $b = $this->body($r);
        $a = $this->newAccount($b, null, MailAccount::SHARED);
        if (!$a instanceof MailAccount) {
            return $this->refuse($a);
        }
        $a->setDisplayName(trim(self::str($b['displayName'] ?? '')) ?: $a->getName());
        $this->em->persist($a);
        $this->setTeam($a, (array) ($b['members'] ?? []));
        $this->em->flush();
        $this->setInvited($a, (array) ($b['invited'] ?? []));
        $this->em->flush();
        $this->audit->log($this->me(), 'shared_created', $a->getAddress());

        return new JsonResponse($this->sharedJson($a));
    }

    #[Route('/shared/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function updateShared(int $id, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $id, 'kind' => MailAccount::SHARED]) ?? throw $this->createNotFoundException();
        $b = $this->body($r);
        if (!empty($b['displayName'])) { $a->setDisplayName(trim(self::str($b['displayName']))); }
        if (null !== $error = $this->change($a, $b)) {
            return $this->refuse($error);
        }
        if (isset($b['members'])) {
            $this->setTeam($a, (array) $b['members']);
        }
        if (isset($b['invited'])) {
            $this->setInvited($a, (array) $b['invited']);
        }
        $this->em->flush();

        return new JsonResponse($this->sharedJson($a));
    }

    #[Route('/shared/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function removeShared(int $id, \App\Service\Avatars $avatars): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $id, 'kind' => MailAccount::SHARED]) ?? throw $this->createNotFoundException();
        $this->audit->log($this->me(), 'shared_removed', $a->getAddress());
        $avatars->remove($a);
        $this->em->remove($a);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** @param list<mixed>|array<mixed> $ids */
    private function setTeam(MailAccount $a, array $ids): void
    {
        $ids = array_map('intval', $ids);
        foreach ($this->em->getRepository(SharedAccess::class)->findBy(['account' => $a]) as $s) {
            if (!\in_array($s->getMember()->getId(), $ids, true)) {
                $this->em->remove($s);
            } else {
                $ids = array_diff($ids, [$s->getMember()->getId()]);
            }
        }
        foreach ($ids as $mid) {
            $m = $this->em->find(Member::class, $mid);
            if ($m) {
                $this->em->persist(new SharedAccess($a, $m));
            }
        }
    }

    /** @return list<Invitation> open invitations of new people */
    private function invitations(): array
    {
        return array_values(array_filter($this->em->getRepository(Invitation::class)->findAll(), static fn (Invitation $i) => null === $i->getResetFor()));
    }

    /** @param array<mixed> $ids invitations that get access */
    private function setInvited(MailAccount $a, array $ids): void
    {
        $ids = array_map('intval', $ids);
        foreach ($this->invitations() as $i) {
            $boxes = array_values(array_diff($i->getSharedBoxes(), [(int) $a->getId()]));
            $i->setSharedBoxes(\in_array($i->getId(), $ids, true) ? [...$boxes, (int) $a->getId()] : $boxes);
        }
    }

    #[Route('/accounts', methods: ['GET'])]
    public function personal(): JsonResponse
    {
        $list = array_filter($this->em->getRepository(MailAccount::class)->findBy([], ['main' => 'DESC', 'position' => 'ASC', 'id' => 'ASC']), static fn (MailAccount $a) => !$a->isShared());

        return new JsonResponse(array_values(array_map(fn (MailAccount $a) => ['owner' => $a->getOwner()?->getId(), 'invitation' => $a->getInvitation()?->getId()] + $this->boxJson($a), $list)));
    }

    #[Route('/members/{id}/accounts', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function createPersonal(int $id, Request $r): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        $b = $this->body($r);
        $a = $this->newAccount($b, $m, MailAccount::PROTECTED);
        if (!$a instanceof MailAccount) {
            return $this->refuse($a);
        }
        $a->setDisplayName($m->getName());
        $a->setSetupBy($this->me());
        $a->setPosition(\count($this->mail->accounts($m)));
        $this->personalize($a, $b);
        $this->em->persist($a);
        $this->em->flush();
        $this->audit->log($this->me(), 'account_protected', $m->getName());

        return new JsonResponse(['owner' => $m->getId()] + $this->boxJson($a));
    }

    #[Route('/invitations/{id}/accounts', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function createInvited(int $id, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $inv = $this->em->find(Invitation::class, $id);
        if (null === $inv || null !== $inv->getResetFor()) {
            throw $this->createNotFoundException();
        }
        $b = $this->body($r);
        $a = $this->newAccount($b, null, MailAccount::PROTECTED);
        if (!$a instanceof MailAccount) {
            return $this->refuse($a);
        }
        $a->setInvitation($inv);
        $a->setDisplayName($inv->getName());
        $a->setSetupBy($this->me());
        $this->personalize($a, $b);
        $this->em->persist($a);
        $this->em->flush();

        return new JsonResponse(['owner' => null, 'invitation' => $id] + $this->boxJson($a));
    }

    #[Route('/invitations/{id}/accounts/{aid}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}', 'aid' => '\d{1,18}'])]
    public function updateInvited(int $id, int $aid, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $aid, 'invitation' => $id]) ?? throw $this->createNotFoundException();
        $b = $this->body($r);
        if (null !== $error = $this->change($a, $b)) {
            return $this->refuse($error);
        }
        $this->personalize($a, $b);
        $this->em->flush();

        return new JsonResponse(['owner' => null, 'invitation' => $id] + $this->boxJson($a));
    }

    #[Route('/invitations/{id}/accounts/{aid}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}', 'aid' => '\d{1,18}'])]
    public function removeInvited(int $id, int $aid): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $aid, 'invitation' => $id]) ?? throw $this->createNotFoundException();
        $this->passOn($a);
        $this->em->remove($a);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/members/{id}/accounts/{aid}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}', 'aid' => '\d{1,18}'])]
    public function updatePersonal(int $id, int $aid, Request $r): JsonResponse
    {
        $a = $this->personalAccount($id, $aid);
        $b = $this->body($r);
        if (null !== $error = $this->change($a, $b)) {
            return $this->refuse($error);
        }
        $this->personalize($a, $b);
        $this->em->flush();

        return new JsonResponse(['owner' => $id] + $this->boxJson($a));
    }

    #[Route('/members/{id}/accounts/{aid}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}', 'aid' => '\d{1,18}'])]
    public function removePersonal(int $id, int $aid): JsonResponse
    {
        $a = $this->personalAccount($id, $aid);
        $this->audit->log($this->me(), 'account_removed', $a->getAddress());
        $this->passOn($a);
        $this->em->remove($a);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** @return list<MailAccount> the other private mailboxes of the same person or invitation, main mailbox first */
    private function siblings(MailAccount $a): array
    {
        $who = null !== $a->getOwner() ? ['owner' => $a->getOwner()] : ['invitation' => $a->getInvitation()];

        return array_values(array_filter($this->em->getRepository(MailAccount::class)->findBy($who, ['main' => 'DESC', 'position' => 'ASC', 'id' => 'ASC']), static fn (MailAccount $x) => $x !== $a && !$x->isShared()));
    }

    /**
     * Exactly one is always the main mailbox; it is deselected only by choosing another.
     *
     * @param array<string, mixed> $b
     */
    private function personalize(MailAccount $a, array $b): void
    {
        $others = $this->siblings($a);
        if (isset($b['signature'])) {
            $a->setSignature(Signature::clean(self::str($b['signature'])));
        } elseif (null === $a->getId() && $others) {
            $a->setSignature($others[0]->getSignature());
        }
        $new = match (true) {
            !empty($b['main']) => $a,
            [] !== array_filter([$a, ...$others], static fn (MailAccount $x) => $x->isMain()) => null,
            // None chosen yet, for example after restoring an older backup: the one that came first so far
            [] === $others || (null !== $a->getId() && [$a->getPosition(), $a->getId()] < [$others[0]->getPosition(), $others[0]->getId()]) => $a,
            default => $others[0],
        };
        foreach (null === $new ? [] : [$a, ...$others] as $x) {
            $x->setMain($x === $new);
        }
    }

    /** Before removal: the next one becomes the main mailbox. If it was the last, its signature is kept for the shared ones */
    private function passOn(MailAccount $a): void
    {
        $others = $this->siblings($a);
        if (!$others) {
            ($a->getOwner() ?? $a->getInvitation())?->setSignature($a->getSignature());
        } elseif ($a->isMain()) {
            $others[0]->setMain(true);
        }
    }

    private function personalAccount(int $id, int $aid): MailAccount
    {
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $aid, 'owner' => $id]);
        if (null === $a || $a->isShared()) {
            throw $this->createNotFoundException();
        }

        return $a;
    }

    /** @return array<string, mixed> */
    private function boxJson(MailAccount $a): array
    {
        return ['id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'displayName' => $a->getDisplayName(), 'main' => $a->isMain(), 'signature' => Signature::html($a->getSignature()), 'error' => null === $a->getError() ? null : $this->say($a->getError()),
            'server' => ['imapHost' => $a->getImapHost(), 'imapPort' => $a->getImapPort(), 'imapSecurity' => $a->getImapSecurity(), 'smtpHost' => $a->getSmtpHost(), 'smtpPort' => $a->getSmtpPort(), 'smtpSecurity' => $a->getSmtpSecurity(), 'login' => $a->getLogin()]];
    }

    /** @param array<string, mixed> $b */
    private static function badSignature(array $b): ?string
    {
        try {
            Signature::clean(self::str($b['signature'] ?? ''));

            return null;
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    private function refuse(Refused|string $e): JsonResponse
    {
        return $e instanceof Refused ? $this->fail($e->getMessage(), with: ['%why%' => $e->why]) : $this->fail($e);
    }

    /**
     * New credentials are tested against the server.
     *
     * @param array<string, mixed> $b
     */
    private function change(MailAccount $a, array $b): Refused|string|null
    {
        if (null !== $bad = self::badSignature($b)) {
            return $bad;
        }
        if (!empty($b['name'])) { $a->setName(mb_substr(trim(self::str($b['name'])), 0, 80)); }
        $serverChanged = !empty($b['imapHost']) && [self::str($b['imapHost']), (int) self::str($b['imapPort'] ?? 993), self::str($b['imapSecurity'] ?? 'ssl'), self::str($b['smtpHost'] ?? ''), (int) self::str($b['smtpPort'] ?? 465), self::str($b['smtpSecurity'] ?? 'ssl'), self::str($b['login'] ?? '')]
            !== [$a->getImapHost(), $a->getImapPort(), $a->getImapSecurity(), $a->getSmtpHost(), $a->getSmtpPort(), $a->getSmtpSecurity(), $a->getLogin()];
        // The stored password never goes to a server other than the one it was entered for
        if ($serverChanged && empty($b['password'])) {
            return 'admin.server_password';
        }
        if ($serverChanged) {
            $a->setServer(self::str($b['imapHost']), (int) self::str($b['imapPort'] ?? 993), self::str($b['imapSecurity'] ?? 'ssl'), self::str($b['smtpHost'] ?? ''), (int) self::str($b['smtpPort'] ?? 465), self::str($b['smtpSecurity'] ?? 'ssl'), self::str($b['login'] ?? $a->getAddress()) ?: $a->getAddress());
        }
        if (!empty($b['password'])) {
            $a->setPassword(self::str($b['password']));
        }
        if ($serverChanged || !empty($b['password'])) {
            $error = $this->mail->checkServers($a) ?? $this->mail->gateway($a)->test($a);
            if (null !== $error) {
                return $error;
            }
            $a->ok();
            $this->audit->log($this->me(), 'account_server', $a->getAddress());
        }

        return null;
    }

    /** @param array<string, mixed> $b */
    private function newAccount(array $b, ?Member $owner, string $kind): MailAccount|Refused|string
    {
        if (null !== $bad = self::badSignature($b)) {
            return $bad;
        }
        $address = trim(self::str($b['address'] ?? ''));
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return 'admin.bad_address';
        }
        if (null !== $this->em->getRepository(MailAccount::class)->findOneBy(['address' => $address, 'kind' => MailAccount::SHARED])) {
            return 'admin.address_taken';
        }
        $p = Providers::detect($address);
        if ($p['refused'] ?? false) {
            return 'admin.microsoft';
        }
        $a = new MailAccount($owner, $kind, trim(self::str($b['name'] ?? '')) ?: (string) strstr($address, '@', true), $address, '');
        if (!empty($b['imapHost'])) {
            $a->setServer(self::str($b['imapHost']), (int) self::str($b['imapPort'] ?? 993), self::str($b['imapSecurity'] ?? 'ssl'), self::str($b['smtpHost'] ?? ''), (int) self::str($b['smtpPort'] ?? 465), self::str($b['smtpSecurity'] ?? 'ssl'), (self::str($b['login'] ?? '') ?: $address));
        } elseif (null !== $p) {
            $a->setServer($p['imap'][0], $p['imap'][1], $p['imap'][2], $p['smtp'][0], $p['smtp'][1], $p['smtp'][2], $address);
        } else {
            $d = substr((string) strrchr($address, '@'), 1);
            $a->setServer('imap.'.$d, 993, 'ssl', 'smtp.'.$d, 465, 'ssl', $address);
        }
        $a->setPassword(self::str($b['password'] ?? ''));

        return $this->mail->checkServers($a) ?? $this->mail->gateway($a)->test($a) ?? $a;
    }
}
