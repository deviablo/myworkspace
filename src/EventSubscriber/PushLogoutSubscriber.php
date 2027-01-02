<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Push\PushDevices;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class PushLogoutSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly PushDevices $devices, private readonly Connection $db) {}

    public static function getSubscribedEvents(): array { return [LogoutEvent::class => ['onLogout', 100]]; }

    public function onLogout(LogoutEvent $e): void
    {
        if ($e->getRequest()->hasSession()) {
            $s = $e->getRequest()->getSession();
            $sid = $s->get('_ws_sid');
            $this->devices->endSession($s->getId(), \is_string($sid) ? $sid : '');
            $this->db->executeStatement('DELETE FROM member_sessions WHERE session_id IN (?, ?)', [$s->getId(), \is_string($sid) ? $sid : '']);
        }
    }
}
