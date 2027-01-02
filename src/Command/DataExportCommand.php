<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Absence;
use App\Entity\AuditEntry;
use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\Member;
use App\Entity\MemberSession;
use App\Entity\Subscription;
use App\Entity\Workplace;
use App\Service\Agent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * GDPR access request (articles 15 and 20): all data of a person as JSON. The interface deliberately has no export;
 * the operator creates it on the server on request.
 */
#[AsCommand(name: 'workspace:export-person', description: 'Prints everything stored about a person as JSON (GDPR, articles 15 and 20)')]
final class DataExportCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Agent $agent)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('login', InputArgument::REQUIRED, 'Username');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $m = $this->em->getRepository(Member::class)->findOneBy(['login' => mb_strtolower((string) $input->getArgument('login'))]);
        if (!$m instanceof Member) {
            $output->writeln('<error>There is no such username.</error>');

            return Command::FAILURE;
        }
        $data = [
            'created' => date(DATE_ATOM),
            'person' => [
                'name' => $m->getName(), 'login' => $m->getLogin(), 'color' => $m->getColor(), 'role' => $m->getRole(),
                'created' => $m->getCreatedAt()->format(DATE_ATOM), 'last_active' => $m->getLastActiveAt()?->format(DATE_ATOM),
                'signature' => \App\Mail\Signature::text($m->getSignature()), 'mailboxes' => array_map(static fn (\App\Entity\MailAccount $a) => ['address' => $a->getAddress(), 'main' => $a->isMain(), 'signature' => \App\Mail\Signature::text($a->getSignature())], $this->em->getRepository(\App\Entity\MailAccount::class)->findBy(['owner' => $m], ['id' => 'ASC'])), 'own_picture' => null !== $m->getAvatar(), 'workdays' => $m->getWorkdays(), 'homeoffice_days' => $m->getHomeofficeDays(),
                'second_factor' => $m->hasTotp() || [] !== $m->getPasskeys(), 'backup_codes_left' => $m->countBackupCodes(),
            ],
            'notes' => array_map(fn (\App\Entity\Note $n) => ['title' => $n->getTitle(), 'text' => \App\Notes\NoteContent::text($n->getBody()), 'shared_with_all' => $n->isSharedAll(), 'in_trash' => $n->isDeleted(), 'files' => array_map(static fn (\App\Entity\NoteFile $f) => $f->getName(), $this->em->getRepository(\App\Entity\NoteFile::class)->findBy(['note' => $n], ['id' => 'ASC'])), 'created' => $n->getCreatedAt()->format(DATE_ATOM), 'changed' => $n->getUpdatedAt()->format(DATE_ATOM)], $this->em->getRepository(\App\Entity\Note::class)->findBy(['owner' => $m], ['id' => 'ASC'])),
            'contacts' => array_map(static fn (\App\Entity\Contact $c) => array_diff_key($c->json(), ['id' => 1, 'box' => 1]), $this->em->getRepository(\App\Entity\Contact::class)->findBy(['owner' => $m, 'deleted' => false], ['name' => 'ASC'])),
            'tasks' => array_map(fn (\App\Entity\Task $t) => ['title' => $t->getTitle(), 'description' => $t->getNote(), 'minutes' => $t->getMinutes(), 'kind' => $t->isTeam() ? 'team' : 'own', 'project' => $t->getProject()?->getName(), 'repeat' => $t->getRepeat(), 'weekdays' => $t->getWeekdays(), 'private' => $t->isPrivate(), 'done' => $t->getDoneAt()?->format(DATE_ATOM),
                'calendar' => array_map(static fn (\App\Entity\TaskSlot $s) => ['day' => $s->getDay()?->format('Y-m-d'), 'start' => \sprintf('%02d:%02d', intdiv($s->getStart(), 60), $s->getStart() % 60), 'minutes' => $s->getMinutes()], $this->em->getRepository(\App\Entity\TaskSlot::class)->findBy(['task' => $t], ['day' => 'ASC']))],
                $this->em->getRepository(\App\Entity\Task::class)->findBy(['assignee' => $m], ['id' => 'ASC'])),
            'events' => array_map(static fn (Event $e) => ['title' => $e->getTitle(), 'start' => $e->getStartsAt()->format('Y-m-d H:i'), 'end' => $e->getEndsAt()->format('Y-m-d H:i'), 'place' => $e->getLocation(), 'note' => $e->getNote(), 'private' => $e->isPrivate(), 'repeat' => $e->getRepeat(), 'weekdays' => $e->getWeekdays()],
                $this->em->getRepository(Event::class)->findBy(['owner' => $m], ['startsAt' => 'ASC'])),
            'invited_to' => array_map(static fn (EventAttendee $a) => ['title' => $a->getEvent()->getTitle(), 'start' => $a->getEvent()->getStartsAt()->format('Y-m-d H:i'), 'from' => $a->getEvent()->getOwner()->getName()], $this->em->getRepository(EventAttendee::class)->findBy(['member' => $m])),
            'workplaces' => array_map(static fn (Workplace $w) => ['day' => $w->getDay()->format('Y-m-d'), 'place' => $w->getPlace()], $this->em->getRepository(Workplace::class)->findBy(['member' => $m], ['day' => 'ASC'])),
            'absences' => array_map(static fn (Absence $a) => ['day' => $a->getDay()->format('Y-m-d'), 'place' => $a->getKind(), 'start' => $a->getStart(), 'minutes' => $a->getMinutes()], $this->em->getRepository(Absence::class)->findBy(['member' => $m], ['day' => 'ASC', 'start' => 'ASC'])),
            'booking_links' => array_map(static fn (BookingLink $l) => ['title' => $l->getTitle(), 'minutes' => $l->getDuration(), 'video_link' => $l->getVideoUrl(), 'address' => $l->getAddress()], $this->em->getRepository(BookingLink::class)->findBy(['owner' => $m])),
            'subscribed_calendars' => array_map(static fn (Subscription $s) => ['name' => $s->getName(), 'address' => $s->getUrl()], $this->em->getRepository(Subscription::class)->findBy(['member' => $m])),
            'devices' => array_map(fn (MemberSession $s) => ['device' => $this->agent->label($s->getAgent()), 'since' => $s->getCreatedAt()->format(DATE_ATOM), 'last_seen' => $s->getLastSeen()->format(DATE_ATOM)], $this->em->getRepository(MemberSession::class)->findBy(['member' => $m])),
            'log' => array_map(fn (AuditEntry $e) => ['event' => $e->getEvent(), 'detail' => $e->getDetail(), 'device' => $this->agent->label($e->getAgent()), 'address' => $e->getIp(), 'time' => $e->getCreatedAt()->format(DATE_ATOM)], $this->em->getRepository(AuditEntry::class)->findBy(['member' => $m], ['createdAt' => 'ASC'])),
        ];
        $output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}
