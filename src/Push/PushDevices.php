<?php

declare(strict_types=1);

namespace App\Push;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Entity\PushDevice;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Devices with notifications: at most five per person. Signing out ends delivery. If a session merely expires because the
 * workspace was closed, notifications still arrive, otherwise there would be no reminder the next morning.
 */
final class PushDevices
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db) {}

    public function find(string $endpoint): ?PushDevice { return $this->em->getRepository(PushDevice::class)->findOneBy(['hash' => PushDevice::hash($endpoint)]); }

    /** @return list<PushDevice> most recently used first */
    public function of(Member $m): array { return $this->em->getRepository(PushDevice::class)->findBy(['member' => $m], ['lastSeen' => 'DESC', 'id' => 'DESC']); }

    /**
     * Adds or refreshes a device. If someone else signs in on the same browser, it belongs to them from then on;
     * the browser must know its secret key for that.
     */
    public function register(Member $m, string $endpoint, string $p256dh, string $auth, string $session, string $agent): void
    {
        if (!Courier::allowed($endpoint)) {
            throw new \InvalidArgumentException('push.bad_device');
        }
        // Also validates the keys
        Encryption::encrypt('', $p256dh, $auth);
        $d = $this->find($endpoint);
        if (null !== $d && $d->getMember() !== $m && !hash_equals($d->getAuth(), $auth)) {
            throw new \InvalidArgumentException('push.bad_device');
        }
        $d ??= new PushDevice($m, $endpoint);
        $d->seen($m, $p256dh, $auth, $session, $agent);
        $this->em->persist($d);
        $this->em->flush();
        foreach (\array_slice($this->of($m), PushDevice::MAX) as $old) {
            $this->em->remove($old);
        }
        $this->em->flush();
    }

    public function remove(PushDevice $d): void
    {
        $this->em->remove($d);
        $this->em->flush();
    }

    public function endSession(string ...$ids): void
    {
        foreach (array_filter($ids) as $id) {
            $this->db->executeStatement('DELETE FROM push_devices WHERE session = ?', [$id]);
        }
    }

    public function endAll(Member $m, string $keep = ''): void { $this->db->executeStatement('DELETE FROM push_devices WHERE member_id = ? AND (session <> ? OR ? = ?)', [$m->getId(), $keep, $keep, '']); }

    public function moveSession(string $old, string $new): void { $this->db->executeStatement('UPDATE push_devices SET session = ? WHERE session = ?', [$new, $old]); }

    public function cleanup(\DateTimeImmutable $now): void
    {
        $this->db->executeStatement('DELETE FROM push_devices WHERE last_seen < ?', [$now->modify('-'.MemberSession::REMEMBER.' seconds')->format('Y-m-d H:i:s')]);
        $this->db->executeStatement('DELETE FROM push_messages WHERE due_at < ?', [$now->modify('-1 day')->format('Y-m-d H:i:s')]);
    }
}
