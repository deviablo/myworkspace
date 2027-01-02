<?php

declare(strict_types=1);

namespace App\Cron;

use App\Entity\AuditEntry;
use App\Entity\MailAccount;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Service\Backup;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Background work without a daemon: one call works for about 20 seconds at most.
 * A database lock keeps two runs from working at the same time.
 */
final class CronRunner
{
    public const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly InstallState $state,
        private readonly Backup $backup,
        private readonly \App\Mail\MailService $mail,
        private readonly \App\Calendar\GuestInvites $invites,
        private readonly \App\Calendar\Subscriptions $subs,
        private readonly LoggerInterface $logger,
        private readonly \App\Service\Updates $updates,
        private readonly \App\Notes\NoteContent $notes,
        private readonly \App\Notes\NoteFiles $files,
        private readonly \App\Notes\Notes $trash,
        private readonly \App\Mail\MailRules $rules,
        private readonly \App\Mail\SharedBox $shared,
        private readonly \App\Calendar\PresenceHistory $presence,
        private readonly \App\Tasks\Projects $projects,
        private readonly \App\Service\Team $team,
        private readonly \App\Security\Devices $devices,
        private readonly \App\Push\Push $push,
        private readonly \App\Push\PushDevices $pushDevices,
        private readonly \App\Service\Sealed $sealed,
        private readonly ManagerRegistry $doctrine,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        #[Autowire(service: 'cache.rate_limiter')] private readonly CacheItemPoolInterface $limits,
    ) {}

    /** If the cron job has not run for ten minutes, every open workspace helps out (see ChangesController) */
    public function missing(): bool
    {
        $last = $this->em->find(WorkspaceSettings::class, 1)?->getLastCronRun();

        return null === $last || $last < new \DateTimeImmutable('-10 minutes');
    }

    /**
     * @param bool $helped called from an open workspace, not by the cron job: System then keeps reporting the cron job as missing
     *
     * @return array{ran: bool, tasks: list<string>}
     */
    public function tick(?\DateTimeImmutable $now = null, bool $helped = false): array
    {
        $now ??= new \DateTimeImmutable();
        $lock = $this->state->paths->cronLock();
        if (1 !== (int) $this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock])) {
            return ['ran' => false, 'tasks' => []];
        }
        $start = microtime(true);
        $done = [];
        try {
            $ws = $this->em->find(WorkspaceSettings::class, 1);
            if (null === $ws) {
                return ['ran' => true, 'tasks' => []];
            }
            if (!$helped) {
                $ws->setLastCronRun($now);
                $this->em->flush();
            }
            if (!$this->state->isInstalled()) {
                return ['ran' => true, 'tasks' => ['seen']];
            }
            $left = fn () => self::BUDGET_SECONDS - (microtime(true) - $start);

            $this->step('cleanup', fn () => $this->cleanup($now));
            // Symfony does not delete expired entries by itself
            $this->step('cache', function (): void {
                foreach ([$this->cache, $this->limits] as $pool) {
                    $pool instanceof PruneableInterface && $pool->prune();
                }
            });
            $this->step('presence', fn () => $this->presence->fixPast($now->setTime(0, 0)));
            $this->step('devices', function () use ($now): void {
                $this->devices->cleanup();
                $this->pushDevices->cleanup($now);
            });
            $done[] = 'cleanup';

            if ($this->notify($now) > 0) {
                $done[] = 'push';
            }

            // Back up once a day, in pieces over as many runs as needed. Before anything that reads foreign content:
            // that can abort a run in the worst case, and the backup must never depend on it.
            $this->step('backup', function () use ($now, $left, &$done): void {
                if ($this->backup->due($now) && $this->backup->night(microtime(true) + $left() - 3)) {
                    $done[] = 'backup';
                    $this->trash->purge();
                    foreach ($this->em->getRepository(\App\Entity\Note::class)->findAll() as $note) {
                        $this->notes->prune($note);
                    }
                    $this->files->sweep();
                }
            });
            $this->step('updates', function () use ($now, $left): void {
                $this->backup->cleanup();
                if ($left() > 5) {
                    $this->updates->look($now);
                    $this->updates->cleanup(microtime(true) + $left() - 3);
                }
            });

            $this->step('sealed', function () use ($now, $left): void {
                if ($left() > 8) {
                    $this->sealed->look($now);
                }
            });

            $this->step('outbox', function () use (&$done): void {
                if ($this->mail->retryOutbox() > 0) {
                    $done[] = 'sent';
                }
            });
            $this->step('mail', fn () => $this->mail($now, $left));
            $done[] = 'mail';
            if ($left() > 9) {
                $this->notify($now);
            }

            $this->step('replies', function () use ($left, &$done): void {
                if ($left() > 8 && $this->invites->processReplies(microtime(true) + $left() - 6) > 0) {
                    $done[] = 'replies';
                }
            });

            // Subscribed calendars every 30 minutes, and last: whatever foreign servers deliver must not hold up anything else
            $this->step('subscriptions', function () use ($left, &$done): void {
                if ($left() > 5 && $this->subs->refreshDue(null, 3, microtime(true) + $left() - 3) > 0) {
                    $done[] = 'subscriptions';
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('Cron: '.$e->getMessage(), ['exception' => $e]);
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        return ['ran' => true, 'tasks' => $done];
    }

    private function step(string $name, \Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            $this->logger->error('Cron, '.$name.': '.$e->getMessage(), ['exception' => $e]);
        }
        // After a database error Doctrine accepts nothing until it is reset
        if (!$this->em->isOpen()) {
            $this->doctrine->resetManager();
        }
    }

    private function notify(\DateTimeImmutable $now): int
    {
        $n = 0;
        $this->step('push', function () use ($now, &$n): void { $n = $this->push->run($now); });

        return $n;
    }

    /** @param \Closure(): float $left */
    private function mail(\DateTimeImmutable $now, \Closure $left): void
    {
        $single = $this->team->isSingle();
        foreach (array_map(static fn (MailAccount $a) => (int) $a->getId(), $this->em->getRepository(MailAccount::class)->findBy([], ['id' => 'ASC'])) as $id) {
            if ($left() < 12) {
                break;
            }
            $this->step('mail', function () use ($id, $single, $now): void {
                $acc = $this->em->find(MailAccount::class, $id);
                if (null === $acc || ($single && $acc->isShared()) || (null !== $acc->getNextCheck() && $acc->getNextCheck() > $now)) {
                    return;
                }
                try {
                    $this->rules->run($acc, $now);
                    $team = $acc->isShared() ? $this->mail->team($acc) : [];
                    $team ? $this->shared->refresh($acc, $team[0]) : $acc->setUnread($this->mail->gateway($acc)->unreadInbox($acc));
                    $this->push->newMail($acc, $now);
                    $acc->ok();
                } catch (\Throwable) {
                    $acc->fail('mail.login_failed');
                }
                $this->em->flush();
            });
        }
    }

    private function cleanup(\DateTimeImmutable $now): void
    {
        $f = static fn (\DateTimeImmutable $d) => $d->format('Y-m-d H:i:s');
        // Working from home and absences are kept for the current and previous year, fully cancelled events until the day after
        foreach (['workplace', 'absences'] as $table) {
            $this->db->executeStatement('DELETE FROM '.$table.' WHERE day < ?', [$now->modify('first day of january last year')->format('Y-m-d')]);
        }
        $since = \App\Tasks\Planning::keepSince()->format('Y-m-d');
        $this->db->executeStatement('DELETE FROM tasks WHERE done_at < ? OR repeat_until < ?', [$since, $since]);
        $this->db->executeStatement('DELETE FROM task_slots WHERE day < ?', [$since]);
        $this->db->executeStatement('DELETE FROM events WHERE cancelled_at IS NOT NULL AND ends_at < ? AND recurrence = ?', [$f($now->modify('-1 day')->setTime(0, 0)), '']);
        $this->projects->sweep();
        foreach (glob($this->state->uploadDir().'/*/*') ?: [] as $up) {
            if (filemtime($up) < $now->getTimestamp() - 86400) {
                @unlink($up);
            }
        }
        $this->db->executeStatement('DELETE FROM audit_log WHERE created_at < ?', [$now->modify('-'.AuditEntry::KEEP_DAYS.' days')->format('Y-m-d H:i:s')]);
        $this->db->executeStatement('DELETE FROM invitations WHERE expires_at < ?', [$now->modify('-7 days')->format('Y-m-d H:i:s')]);
        $this->db->executeStatement('DELETE ms FROM member_sessions ms LEFT JOIN sessions s ON s.sess_id = ms.session_id WHERE s.sess_id IS NULL AND ms.last_seen < ?', [$now->modify('-8 hours')->format('Y-m-d H:i:s')]);
    }
}
