<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Absence;
use App\Entity\Contact;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\Invitation;
use App\Entity\MailAccount;
use App\Entity\MailThreadState;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\Project;
use App\Entity\NoteFile;
use App\Entity\NotePin;
use App\Entity\NoteShare;
use App\Entity\SharedAccess;
use App\Entity\Sprint;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;
use App\Entity\Task;
use App\Entity\TaskSlot;
use App\Entity\Workplace;
use App\Entity\WorkspaceSettings;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Increments the area's counter on every change. The browser asks only for these numbers
 * and loads only when one has changed. They reveal nothing about the content.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class Changes
{
    private const AREAS = [
        Task::class => ['tasks'], Project::class => ['tasks'], Sprint::class => ['tasks'], TaskSlot::class => ['calendar', 'tasks'],
        Event::class => ['calendar'], EventAttendee::class => ['calendar'], EventGuest::class => ['calendar'], Workplace::class => ['calendar', 'tasks'], Absence::class => ['calendar'],
        Subscription::class => ['calendar'], SubscriptionEvent::class => ['calendar'],
        MailAccount::class => ['mail'], MailThreadState::class => ['mail'], SharedAccess::class => ['mail'],
        Note::class => ['notes'], NoteShare::class => ['notes', 'tasks'], NotePin::class => ['notes'], NoteFile::class => ['notes'], Contact::class => ['contacts'],
        Member::class => ['calendar', 'people', 'tasks'], Invitation::class => ['people'], WorkspaceSettings::class => ['calendar', 'tasks'],
    ];

    private const QUIET = ['lastCronRun', 'backupDownloadedAt', 'updateHint', 'lastActiveAt', 'presenceFixed', 'presenceSince', 'password', 'passwordAt', 'totpSecret', 'backupCodes', 'editingBy', 'editingAt', 'rulesUid', 'pushUid', 'push', 'nextCheck', 'failCount', 'nextFetch', 'fails', 'heartbeat'];

    /** @var array<string, true> */
    private array $touched = [];

    public function __construct(private readonly Connection $db) {}

    public function onFlush(OnFlushEventArgs $a): void
    {
        $uow = $a->getObjectManager()->getUnitOfWork();
        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityDeletions()] as $e) {
            $this->touch($e);
        }
        foreach ($uow->getScheduledEntityUpdates() as $e) {
            $what = array_keys($uow->getEntityChangeSet($e));
            if (array_diff($what, self::QUIET)) {
                $this->touch($e);
            }
            // Deleted, restored or shared differently: tasks show or hide the link. Writing does not affect that.
            if ($e instanceof Note && array_intersect($what, ['deletedAt', 'sharedAll'])) {
                $this->touched['tasks'] = true;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $a): void
    {
        $areas = array_keys($this->touched);
        $this->touched = [];
        sort($areas);
        foreach ($areas as $area) {
            $this->db->executeStatement('INSERT INTO revisions (area, n) VALUES (?, 1) ON DUPLICATE KEY UPDATE n = n + 1', [$area]);
        }
    }

    /** @return array<string, int> */
    public function current(): array
    {
        $out = array_fill_keys(['calendar', 'contacts', 'mail', 'notes', 'people', 'tasks'], 0);
        foreach ($this->db->fetchAllKeyValue('SELECT area, n FROM revisions') as $area => $n) {
            $out[$area] = (int) $n;
        }

        return $out;
    }

    private function touch(object $e): void
    {
        foreach (self::AREAS[$e::class] ?? [] as $area) {
            $this->touched[$area] = true;
        }
    }
}
