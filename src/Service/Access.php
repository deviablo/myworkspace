<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;
use App\Entity\Member;
use App\Entity\MemberSession;
use App\Entity\WorkspaceSettings;
use App\Push\PushDevices;
use App\Security\CodeTries;
use App\Security\Devices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

final class Access
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db, private readonly PushDevices $push, private readonly Devices $devices, private readonly CodeTries $tries) {}

    /**
     * One at a time: two admins cannot demote each other at the same moment, and there are never more than ten people.
     *
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     */
    public function alone(callable $do): mixed
    {
        return $this->em->wrapInTransaction(function () use ($do) {
            $this->em->find(WorkspaceSettings::class, 1, LockMode::PESSIMISTIC_WRITE);

            return $do();
        });
    }

    /** Anyone only invited or reset does not count */
    public function adminBesides(Member $m): bool
    {
        return 0 < (int) $this->db->fetchOne("SELECT COUNT(*) FROM members WHERE role = ? AND id <> ? AND password NOT IN ('', '!')", [Member::ROLE_ADMIN, $m->getId()]);
    }

    public function drop(Member $m): void
    {
        $this->push->endAll($m);
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $m]) as $s) {
            $this->db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$s->getSessionId()]);
            $this->em->remove($s);
        }
        $this->db->executeStatement('DELETE FROM rememberme_token WHERE username = ?', [$m->getLogin()]);
    }

    /** Also after every change to password, app or passkeys: it throws out any intruder. */
    public function dropOthers(Member $m, Request $r): void
    {
        $current = $r->getSession()->getId();
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $m]) as $s) {
            if ($s->getSessionId() !== $current) {
                $this->devices->end($s);
            }
        }
        $this->push->endAll($m, $current);
        $this->db->executeStatement('DELETE FROM rememberme_token WHERE username = ? AND series <> ?', [$m->getLogin(), Devices::series($r->cookies->get('REMEMBERME')) ?? '']);
        $this->em->flush();
    }

    public function reset(Member $m): string
    {
        $this->drop($m);
        $m->setPassword('!');
        foreach ($m->getPasskeys() as $k) {
            $this->em->remove($k);
        }
        $m->setTotpSecret(null);
        $m->setBackupCodes([]);
        foreach ($this->em->getRepository(Invitation::class)->findBy(['resetFor' => $m]) as $old) {
            $this->em->remove($old);
        }
        $token = Codes::token();
        $this->em->persist(new Invitation($m->getName(), $m->getLogin(), $m->getColor(), $m->getRole(), $token, $m));
        $this->em->flush();
        $this->tries->reset($m);

        return $token;
    }
}
