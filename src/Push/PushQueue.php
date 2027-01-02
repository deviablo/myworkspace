<?php

declare(strict_types=1);

namespace App\Push;

use App\Entity\Event;
use App\Entity\Member;
use App\Entity\PushMessage;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;

final class PushQueue
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Several changes in quick succession result in one notification.
     *
     * @param 'invite'|'booking' $kind
     * @param string             $what invited, changed, cancelled, booked or declined
     * @param array<string, mixed> $data
     */
    public function event(Member $to, string $kind, string $what, Event $ev, array $data = []): void
    {
        if ('invite' === $kind && null !== $ev->getId()) {
            foreach ($this->em->getRepository(PushMessage::class)->findBy(['member' => $to, 'event' => $ev, 'kind' => 'invite', 'doneAt' => null]) as $old) {
                if ('invited' === ($old->getData()['what'] ?? '')) {
                    // Invited and cancelled: nothing to tell. Invited and changed: the invitation already contains the new details
                    $this->em->remove($old);
                    if ('cancelled' === $what) {
                        return;
                    }
                    [$what, $data] = ['invited', $old->getData()];
                    continue;
                }
                $data['news'] = array_values(array_unique([...($old->getData()['news'] ?? []), ...($data['news'] ?? [])]));
                $this->em->remove($old);
            }
        }
        $this->em->persist(new PushMessage($to, $kind, bin2hex(random_bytes(16)), $ev, ['what' => $what] + array_diff_key($data, ['what' => 1]), Clock::now()));
    }
}
