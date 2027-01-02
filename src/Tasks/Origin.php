<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\Task;
use App\Mail\MailService;
use App\Notes\Notes;
use Doctrine\ORM\EntityManagerInterface;

/** Where a task or event comes from: a note or a mail. Only people who may open the original see the reference. */
final class Origin
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly Notes $notes) {}

    /** @param array<string, mixed> $b note: ID or mail: {account, message} */
    public function set(Task|Event $t, array $b, Member $me): void
    {
        if ($t instanceof Task && isset($b['fromNote'])) {
            $n = $this->em->find(Note::class, (int) $b['fromNote']);
            if (!$n instanceof Note || !$this->notes->sees($me, $n)) {
                throw new NotAllowed('origin.note_gone');
            }
            $t->fromNote($n);
        } elseif (isset($b['fromMail']) && \is_array($b['fromMail'])) {
            $a = $this->em->find(MailAccount::class, (int) ($b['fromMail']['account'] ?? 0));
            $id = \is_string($b['fromMail']['message'] ?? null) ? trim($b['fromMail']['message']) : '';
            if (!$a instanceof MailAccount || '' === $id || !$this->mail->canUse($me, $a)) {
                throw new NotAllowed('origin.mail_gone');
            }
            $t->fromMail($a, $id);
        }
    }

    /** @return array<string, mixed>|null */
    public function json(Task|Event $t, Member $me): ?array
    {
        $n = $t instanceof Task ? $t->getOriginNote() : null;
        if (null !== $n) {
            return $this->notes->sees($me, $n) ? ['note' => $n->getId()] : null;
        }
        $a = $t->getOriginAccount();
        if (null !== $a && $this->mail->canUse($me, $a)) {
            return ['account' => $a->getId(), 'message' => $t->getOriginMessage()];
        }

        return null;
    }

    /**
     * Only what the person can see anyway: team tasks, their own tasks and events they attend.
     *
     * @param list<string> $messages
     *
     * @return array{tasks: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public function links(MailAccount $a, array $messages, Member $me): array
    {
        $ids = array_values(array_filter(array_map(static fn (string $m) => mb_substr($m, 0, 255), $messages)));
        $by = ['originAccount' => $a, 'originMessage' => $ids];
        $tasks = $ids ? array_filter($this->em->getRepository(Task::class)->findBy($by, ['id' => 'ASC']), static fn (Task $t) => $t->isTeam() || $t->getAssignee() === $me) : [];
        $events = $ids ? array_filter($this->em->getRepository(Event::class)->findBy($by, ['startsAt' => 'ASC']), fn (Event $e) => null === $e->getCancelledAt() && ($e->getOwner() === $me || null !== $this->em->getRepository(EventAttendee::class)->findOneBy(['event' => $e, 'member' => $me]))) : [];

        return [
            'tasks' => array_values(array_map(static fn (Task $t) => ['id' => $t->getId(), 'title' => $t->getTitle(), 'team' => $t->isTeam(), 'done' => $t->isDone()], $tasks)),
            'events' => array_values(array_map(static fn (Event $e) => ['id' => $e->getId(), 'title' => $e->getTitle(), 'day' => $e->getStartsAt()->format('Y-m-d'), 'start' => $e->getStart()], $events)),
        ];
    }
}
