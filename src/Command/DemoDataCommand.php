<?php

declare(strict_types=1);

namespace App\Command;

use App\Calendar\Holidays;
use App\Calendar\PresenceHistory;
use App\Entity\Absence;
use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\MailAccount;
use App\Entity\MailThreadState;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Entity\Project;
use App\Entity\Sprint;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;
use App\Entity\Task;
use App\Entity\Workplace;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Mail\DemoGateway;
use App\Security\Crypto;
use App\Tasks\Clock;
use App\Tasks\Planning;
use App\Tasks\Sprints;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'workspace:demo', description: 'Legt Beispieldaten an (nur Entwicklung)')]
final class DemoDataCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly DemoGateway $demo,
        private readonly InstallState $install,
        private readonly Sprints $sprints,
        private readonly Planning $planning,
        private readonly PresenceHistory $presence,
        #[Autowire('%kernel.environment%')] private readonly string $env,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('team', InputArgument::OPTIONAL, 'solo, team or ten', 'team')
            ->addArgument('sprint', InputArgument::OPTIONAL, 'planning, running or closing', 'planning');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('dev' !== $this->env) {
            $output->writeln('<error>Only in development.</error>');

            return Command::FAILURE;
        }
        $size = (string) $input->getArgument('team');
        $stage = (string) $input->getArgument('sprint');
        if (!\in_array($size, ['solo', 'team', 'ten'], true) || !\in_array($stage, ['planning', 'running', 'closing'], true)) {
            $output->writeln('<error>For example: workspace:demo ten running</error>');

            return Command::FAILURE;
        }
        $repo = $this->em->getRepository(Member::class);
        $anna = $this->admin();
        $mk = function (string $name, string $login, string $color, array $workdays, array $ho, bool $details = true) use ($repo): Member {
            $m = $repo->findOneBy(['login' => $login]) ?? new Member($name, $login, $color);
            $m->setPassword($this->hasher->hashPassword($m, $login.'-passwort-123'));
            $m->setTotpSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
            $m->setBackupCodes(\App\Service\Codes::backupCodes());
            $m->setColor($color);
            $m->setWorkdays($workdays);
            $m->setHomeofficeDays($ho);
            $m->setShowDetails($details);
            $this->em->persist($m);

            return $m;
        };
        $ben = $mk('Ben Roth', 'ben', '#8a6a4f', [0, 1, 2, 3, 5], [3]);
        $clara = $mk('Clara Weiß', 'clara', '#5f8f3a', [0, 1, 2, 3, 4], [], false);
        $eva = $mk('Eva Brandt', 'eva', '#2a9db0', [0, 1, 2, 3, 4], [0, 4]);
        $more = [];
        if ('ten' === $size) {
            foreach ([['Daniel Vogt', 'daniel'], ['Farid Amini', 'farid'], ['Greta Lang', 'greta'], ['Hannah Ott', 'hannah'], ['Ivo Peters', 'ivo'], ['Jana Kraus', 'jana']] as $i => [$name, $login]) {
                $more[] = $mk($name, $login, Member::COLORS[[1, 2, 3, 4, 8, 9][$i]], [0, 1, 2, 3, 4], []);
            }
        }
        $anna->setColor(Member::COLORS[0]);
        $anna->setHomeofficeDays([2]);
        $anna->setWorkdays([0, 1, 2, 3, 4]);
        foreach ([[480, 990], [480, 1020], [540, 1020], [480, 1020], [480, 810]] as $day => [$start, $end]) {
            $anna->setHoursOn($day, $start, $end);
        }
        $anna->setSignature("Viele Grüße\nAnna Kern\n\nKern Design · Lindenstraße 8 · 50674 Köln");
        $ben->setSignature("Kind regards\nBen Roth");
        $ben->setLanguage('en');
        $this->em->flush();
        $this->em->createQuery('DELETE FROM '.Event::class.' e')->execute();
        $this->em->createQuery('DELETE FROM '.Task::class.' t')->execute();
        $this->em->createQuery('DELETE FROM '.Workplace::class.' w')->execute();
        $this->em->createQuery('DELETE FROM '.Absence::class.' a')->execute();
        $this->em->createQuery('DELETE FROM '.BookingLink::class.' l')->execute();
        $this->em->createQuery('DELETE FROM '.Subscription::class.' s')->execute();

        $mon = new \DateTimeImmutable('monday this week');
        $at = static fn (int $day, string $time) => new \DateTimeImmutable($mon->modify("+$day days")->format('Y-m-d').' '.$time);
        $ev = function (Member $o, string $title, int $day, string $s, string $e, array $opt = []) use ($at): Event {
            $x = new Event($o, $title, $at($day, $s), $at($day, $e));
            $x->setLocation($opt['loc'] ?? '');
            $x->setBlocker($opt['blocker'] ?? 0);
            $x->setPrivate($opt['private'] ?? false);
            $x->setRepeat($opt['repeat'] ?? '');
            $x->setNote($opt['note'] ?? '');
            $x->setHostNews(isset($opt['news']) ? ['kind' => $opt['news']] : null);
            $this->em->persist($x);
            foreach ($opt['with'] ?? [] as $m) {
                $a = new EventAttendee($x, $m);
                $a->see();
                $a->tell($opt['tell'] ?? []);
                $this->em->persist($a);
            }

            return $x;
        };
        $all = [$ben, $clara, $eva, ...$more];
        $ev($anna, 'solo' === $size ? 'Wochenplanung' : 'Teamrunde', 0, '09:00', '10:00', ['repeat' => 'weekly', 'with' => $all]);
        $this->em->persist(new Absence($anna, $at(4, '00:00'), 780, 120));
        $ev($anna, 'Konzentriert arbeiten', 1, '09:00', '10:00');
        $ev($anna, 'Kundentermin Wolf', 1, '14:00', '15:00', ['loc' => 'Wolf GmbH, Hafenstraße 8', 'blocker' => 30, 'note' => 'Muster mitnehmen']);
        $ev($anna, 'Stammtisch', 2, '19:00', '21:00', ['loc' => 'Brauhaus']);
        $ev($anna, 'Workshop Möller', 3, '10:00', '11:30', ['loc' => 'https://video.example/moeller']);
        $ev($anna, 'Zahnarzt', 3, '15:00', '16:00', ['loc' => 'Praxis Dr. Berg', 'private' => true]);
        $booked = $ev($anna, 'Erstberatung mit Mara Lind', 4, '11:30', '12:00', ['loc' => 'https://video.example/anna', 'blocker' => 15, 'news' => 'booked']);
        $this->em->persist(new Absence($ben, $at(3, '00:00'), 660, 150));
        $this->em->persist(new Absence($anna, $at(0, '00:00'), 480, 240, 'home'));
        $this->em->persist(new Absence($ben, $at(1, '00:00'), 480, 180, 'home'));
        $ev($ben, 'Planung Messe', 4, '13:00', '13:45', ['loc' => 'Besprechungsraum', 'with' => [$anna], 'tell' => ['time']]);
        $ev($ben, 'Jour fixe Vertrieb', 2, '16:00', '17:00', ['loc' => 'Besprechungsraum', 'repeat' => 'weekly']);
        $ev($ben, 'Netzwerktreffen', 3, '18:30', '20:00', ['loc' => 'IHK']);
        $ev($clara, 'Fotoshooting', 2, '14:00', '16:30', ['loc' => 'Studio']);
        $ev($eva, 'Besichtigung', 0, '13:00', '14:30', ['loc' => 'Lindenallee 17', 'blocker' => 30]);
        foreach ($more as $i => $m) {
            $ev($m, 'Kundengespräch', $i % 5, \sprintf('%02d:00', 10 + $i), \sprintf('%02d:00', 11 + $i));
        }
        $this->em->flush();
        $this->em->persist($g = new \App\Entity\EventGuest($booked, 'mara@lind.example', 'Mara Lind', bin2hex(random_bytes(16))));
        $g->respond('yes');
        $where = fn (Member $m, int $a, int $b, string $kind) => $this->presence->mark($m, $mon->modify("+$a days"), $mon->modify("+$b days"), $kind, true);
        $where($clara, 8, 9, 'home');
        $where($clara, 10, 11, 'away');
        $where($anna, 14, 15, 'away');
        foreach ($more as $i => $m) {
            $where($m, 7, 7 + $i % 3, $i % 2 ? 'home' : 'away');
        }
        $this->em->flush();
        $link = new BookingLink($anna);
        $link->setTitle('Erstberatung');
        $link->setKinds(['video', 'phone', 'place']);
        $link->setVideoUrl('https://video.example/anna');
        $link->setAddress("Marktplatz 3\n50667 Köln");
        $link->setBlocker(15);
        $this->em->persist($link);
        $day = $mon->modify('+2 days');
        foreach ([['Müllabfuhr', false, [['Papiertonne', $day, $day, true], ['Biotonne', $day->modify('+7 days'), $day->modify('+7 days'), true]]],
            ['IHK-Kurse', true, [['Online-Kurs Steuern', $at(4, '15:00'), $at(4, '16:30'), false], ['Online-Kurs Steuern', $at(11, '15:00'), $at(11, '16:30'), false]]]] as $i => [$name, $blocks, $items]) {
            $sub = new Subscription($anna, 'https://kalender.example/'.$i.'.ics', $name, Subscription::COLORS[$i]);
            $sub->setBlocking($blocks);
            $sub->fetched('');
            (new \ReflectionProperty($sub, 'nextFetch'))->setValue($sub, new \DateTimeImmutable('+10 years'));
            $this->em->persist($sub);
            foreach ($items as [$title, $s, $e, $allDay]) {
                $this->em->persist(new SubscriptionEvent($sub, $title, '', $s, $e, $allDay));
            }
        }
        $this->em->flush();
        $this->mail($anna, $ben, $eva);
        $this->contacts($anna, $ben);
        $this->em->createQuery('DELETE FROM '.\App\Entity\Note::class.' n')->execute();
        foreach ([[$anna, 'Ideen für den Teamtag', "<h2>Vorschläge</h2><ul><li><p>Kletterhalle</p></li><li><p>Kochkurs</p></li></ul><p>Termin im <strong>Juni</strong>, Budget klären.</p>", true], [$anna, 'Anruf Lena Hoffmann', "<p>Angebot bis <strong>Freitag</strong>.</p><p>Rückfrage zu den Lieferzeiten.</p>", false], [$ben, 'Einkauf Büro', "<table><tbody><tr><th><p>Was</p></th><th><p>Menge</p></th></tr><tr><td><p>Druckerpapier</p></td><td><p>5 Pakete</p></td></tr><tr><td><p>Kaffee</p></td><td><p>2 kg</p></td></tr></tbody></table>", true], [$anna, 'Fragen an Clara', '<p>Welche Farben für die Einladung?</p>', false], [$anna, 'Alte Preisliste', '<p>Stand 2025, nicht mehr gültig.</p>', false]] as [$who, $t, $b, $all]) {
            $n = new \App\Entity\Note($who);
            $n->change($who, $t, $b);
            $n->release($who);
            $n->setSharedAll($all);
            $this->em->persist($n);
            $notes[] = $n;
        }
        $this->em->persist(new \App\Entity\NotePin($notes[0], $anna));
        $this->em->persist(new \App\Entity\NoteShare($notes[3], $clara));
        $notes[4]->delete(new \DateTimeImmutable('-2 days'));
        $this->em->flush();
        if ('solo' !== $size) {
            $link = static fn (\App\Entity\Note $n): string => '<a href="/notes/'.$n->getId().'" rel="noopener noreferrer" target="_blank">'.$n->getTitle().'</a>';
            $notes[0]->change($anna, null, $notes[0]->getBody().'<p>Getränke und Kaffee stehen in '.$link($notes[2]).'.</p>');
            $notes[3]->change($anna, null, '<p>Welche Farben für die Einladung? Mehr dazu in '.$link($notes[0]).'.</p>');
            $notes[0]->release($anna);
            $notes[3]->release($anna);
        }
        \App\System\Files::remove($this->install->noteFileDir());
        foreach ([['Angebot Kletterhalle.pdf', 'application/pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]>>endobj\n%".str_repeat('.', 183_000)."\ntrailer<</Root 1 0 R>>\n%%EOF\n"], ['Teilnehmer.csv', 'text/csv', "Name;Dabei\nAnna;ja\nBen;ja\n".str_repeat(";\n", 1200)]] as [$name, $mime, $data]) {
            $key = bin2hex(random_bytes(12));
            \App\System\Files::put($this->install->noteFileDir().'/'.$notes[0]->getId().'/'.$key, $data);
            $this->em->persist(new \App\Entity\NoteFile($notes[0], $key, $name, $mime, \strlen($data)));
        }
        $this->em->flush();
        $people = 'solo' === $size ? [$anna] : [$anna, $ben, $clara, $eva, ...$more];
        $this->em->flush();
        $ids = array_map(static fn (Member $m) => (int) $m->getId(), $people);
        $this->em->clear();
        $this->em->createQuery('DELETE FROM '.Member::class.' m WHERE m.id NOT IN (:ids)')->setParameter('ids', $ids)->execute();
        $people = array_map(fn (int $id) => $this->em->find(Member::class, $id) ?? throw new \LogicException(), $ids);
        $this->tasks($people, $stage);
        $this->settings($people);
        $output->writeln('Demo data created. Accounts: '.implode(', ', array_map(static fn (Member $m) => $m->getLogin(), $people)).', password “<username>-passwort-123”, second factor JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP.');

        return Command::SUCCESS;
    }

    private function admin(): Member
    {
        $ws = $this->em->find(WorkspaceSettings::class, 1);
        if (null === $ws) {
            $ws = new WorkspaceSettings();
            $ws->setHolidayState('Nordrhein-Westfalen');
            $this->em->persist($ws);
        }
        $anna = $this->em->getRepository(Member::class)->findOneBy(['role' => Member::ROLE_ADMIN]);
        if (null === $anna) {
            $anna = new Member('Anna Kern', 'anna', Member::COLORS[0], Member::ROLE_ADMIN);
            $anna->setPassword($this->hasher->hashPassword($anna, 'anna-passwort-123'));
            Crypto::createKey();
            $anna->setTotpSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
            $anna->setBackupCodes(\App\Service\Codes::backupCodes());
            $this->em->persist($anna);
        }
        $this->em->flush();
        if (!$this->install->isInstalled()) {
            $this->install->markInstalled();
        }

        return $anna;
    }

    /**
     * @param non-empty-list<Member> $people
     */
    private function tasks(array $people, string $stage): void
    {
        $this->em->createQuery('DELETE FROM '.Task::class.' t')->execute();
        $this->em->createQuery('DELETE FROM '.Sprint::class.' s')->execute();
        $today = new \DateTimeImmutable('today');
        $start = match ($stage) {
            'running' => $today->modify('-2 weekdays'), 'closing' => $today->modify('-8 days'), default => $today,
        };
        foreach ([[5, 4], [6, 3], [8, 1], [7, 2]] as $i => [$done, $open]) {
            $from = $start->modify('-'.(28 - 7 * $i).' days');
            $old = new Sprint($i + 1, $from, $from->modify('+4 days'), 1);
            $old->close($done, $open);
            $this->em->persist($old);
        }
        $this->em->createQuery('DELETE FROM '.Project::class.' p')->execute();
        $projects = [];
        foreach (['Neue Website', 'Messe Köln', 'Tagesgeschäft'] as $i => $name) {
            $this->em->persist($projects[] = new Project($name, Project::COLORS[$i]));
        }
        $old = new Project('Umbau Lager', Project::COLORS[4]);
        $old->archive($today->modify('-40 days'));
        $this->em->persist($old);
        $this->em->persist(Task::forTeam('Regale ausmessen', 60, $old));
        $n = 0;
        $team = function (string $title, int $minutes, ?Member $who = null, int $open = 0, ?Member $last = null) use (&$n, $projects): Task {
            $t = Task::forTeam($title, $minutes, $projects[preg_match('/Web|Fotos|Texte|Newsletter/', $title) ? 0 : (preg_match('/Messe|Flyer|Präsentation|Katalog/', $title) ? 1 : 2)]);
            for ($i = 0; $i < $open; ++$i) {
                $t->assign($last);
                $t->carryOver();
            }
            $t->assign($who);
            $t->setPosition($n++);
            $this->em->persist($t);

            return $t;
        };
        $own = function (Member $m, string $title, int $minutes, bool $private = false, string $repeat = ''): Task {
            $t = Task::own($m, $title, $minutes);
            $t->setPrivate($private);
            $t->setRepeat($repeat);
            $t->setWeekdays('weekly' === $repeat ? [0, 3] : []);
            $this->em->persist($t);

            return $t;
        };
        $anna = $people[0];
        $team('Druckerei wechseln, Preise vergleichen', 120, null, 3, $anna);
        $team('Fotos vom Projekt Wolf sortieren', 90, null, 2, $people[2] ?? $anna)->setNote('Warte auf Rückmeldung vom Kunden');
        foreach (['Angebot Möller schreiben' => 120, 'Webseite: Teamseite aktualisieren' => 180, 'Newsletter Februar vorbereiten' => 240, 'Messe: Standplatz buchen' => 30, 'Kundenumfrage auswerten' => 240] as $title => $minutes) {
            $team($title, $minutes);
        }
        if (\count($people) > 5) {
            foreach (['Visitenkarten nachbestellen', 'Angebot Stadtfest', 'Regal im Lager reparieren', 'Datenschutz prüfen', 'Lieferanten vergleichen', 'Kundenkartei aufräumen', 'Flyer Sommeraktion', 'Schulung Kasse', 'Webseite: Bilder tauschen', 'Mietvertrag Halle', 'Versicherung vergleichen', 'Messe: Hotel buchen', 'Preisliste Großkunden', 'Inventur vorbereiten', 'Bewertungen beantworten', 'Telefonanlage testen'] as $i => $title) {
                $team($title, Task::DURATIONS[$i % 10], null, 4 === $i % 11 ? 1 : 0, $anna);
            }
        }
        $jobs = [['Rechnung Hoffmann klären', 45], ['Präsentation Wolf fertig machen', 240], ['Schaufenster planen', 240], ['Lieferanten anrufen', 60], ['Flyer korrigieren', 90], ['Katalog Seite 1 bis 8', 120], ['Lager zählen', 240], ['Ladenplan zeichnen', 90], ['Bewerbungen sichten', 180], ['Texte Startseite', 150],
            ['Preisschilder drucken', 45], ['Muster verschicken', 30], ['Reklamation Kern', 60], ['Kasse testen', 90], ['Fotos beschriften', 120], ['Lieferschein klären', 30], ['Aktion Ostern', 240], ['Tourenplan', 60], ['Rechnungen prüfen', 60], ['Bestellung Kaffee', 15]];
        $given = [];
        foreach ($people as $i => $m) {
            foreach ([2 * $i, 2 * $i + 1] as $k) {
                $given[] = [$team($jobs[$k][0], $jobs[$k][1], $m, 0 === $k ? 1 : 0, $m), $m];
            }
        }
        $trip = $own($anna, 'Bahnkarte verlängern', 15);
        $own($anna, 'Schreibtisch aufräumen', 30);
        $letter = $own($anna, 'Geschenk für Mia', 30, \count($people) > 1);
        $routines = [$own($anna, 'Belege ablegen', 30, false, 'weekly'), $own($anna, 'Postfach leeren', 15, false, 'daily')];
        $this->em->flush();
        try {
            Clock::set($start->format('Y-m-d').' 09:00');
            $day = (int) $start->format('N') > 5 ? $start->modify('next monday') : $start;
            $this->planning->place($routines[0], $anna, $day, 600);
            $this->em->flush();
            $work = $day;
            while (Holidays::isHoliday($work, 'Nordrhein-Westfalen') || (int) $work->format('N') > 5) {
                $work = $work->modify('+1 day');
            }
            $this->planning->place($routines[1], $anna, $work, 660);
            $this->em->flush();
            if ('planning' !== $stage) {
                $this->sprints->start(1);
                foreach ($given as $i => [$t, $m]) {
                    $this->planning->place($t, $m, $work, 540 + 30 * ($i % 4));
                    $this->em->flush();
                    if (0 === $i % 2 || 'closing' === $stage && 0 === $i % 3) {
                        $this->planning->check($t, $m, true);
                    }
                }
            }
            Clock::set(null);
            $this->planning->place($letter, $anna, $today, 960);
            $this->planning->place($trip, $anna, $today->modify('+1 day'), 540);
            $this->em->flush();
        } finally {
            Clock::set(null);
        }
    }

    private function mail(Member $anna, Member $ben, Member $eva): void
    {
        foreach ($this->em->getRepository(MailAccount::class)->findAll() as $old) {
            if ($old->isDemo()) {
                $this->demo->reset($old);
                $this->em->remove($old);
            }
        }
        $this->em->flush();
        $acc = function (?Member $owner, string $kind, string $name, string $addr, string $display, int $pos): MailAccount {
            $a = new MailAccount($owner, $kind, $name, $addr, $display);
            $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
            $a->setPassword('demo');
            $a->setPosition($pos);
            $this->em->persist($a);

            return $a;
        };
        $buero = $acc($anna, MailAccount::PROTECTED, 'Büro', 'anna@kern-design.example', 'Anna Kern', 0);
        $privat = $acc($anna, MailAccount::PROTECTED, 'Privat', 'anna@example.de', 'Anna Kern', 1);
        $info = $acc(null, MailAccount::SHARED, 'Info', 'info@kern-design.example', 'Kern Design', 0);
        $info->setSetupBy($anna);
        $benBuero = $acc($ben, MailAccount::PROTECTED, 'Büro', 'ben@kern-design.example', 'Ben Roth', 0);
        $benBuero->setSetupBy($anna);
        foreach ([$buero, $benBuero] as $a) {
            $a->setMain(true);
            $a->setSignature((string) $a->getOwner()?->getSignature());
        }
        $privat->setSignature("Liebe Grüße\nAnna");
        $this->em->flush();
        foreach ([$buero, $privat, $info, $benBuero] as $a) {
            $this->demo->reset($a);
        }
        foreach ([$anna, $ben, $eva] as $m) {
            $this->em->persist(new SharedAccess($info, $m));
        }
        $n = 0;
        $at = static fn (string $rel) => (new \DateTimeImmutable($rel))->format(DATE_ATOM);
        $put = function (MailAccount $a, string $folder, string $from, string $addr, string $subj, string $html, string $when, array $x = []) use (&$n): array {
            $id = 'demo'.(++$n).'@'.substr((string) strrchr($addr, '@'), 1);
            $m = ['from' => $from, 'fromAddr' => $addr, 'to' => $x['to'] ?? [['name' => $a->getDisplayName(), 'addr' => $a->getAddress()]], 'cc' => [], 'subject' => $subj, 'date' => $when,
                'seen' => $x['seen'] ?? true, 'messageId' => $id, 'inReplyTo' => $x['re'] ?? '', 'references' => isset($x['re']) ? [$x['re']] : [],
                'html' => $html, 'text' => trim(html_entity_decode(strip_tags(str_replace('<br>', "\n", $html)))), 'attachments' => $x['att'] ?? []];
            $this->demo->put($a, $folder, $m);

            return $m;
        };
        $pdf = static fn (string $name) => ['name' => $name, 'mime' => 'application/pdf', 'data' => base64_encode("%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF")];
        $tm = $put($buero, 'INBOX', 'Thomas Möller', 't.moeller@moeller-bau.example', 'Abnahme der Webseite am 3. Dezember', 'Hallo Frau Kern,<br><br>wir würden die Abnahme der neuen Webseite gern am <b>Donnerstag, 3. Dezember, um 10:00 Uhr</b> bei uns machen. Passt Ihnen das?<br><br><img src="https://moeller-bau.example/logo.png" width="120"><br>Viele Grüße<br>Thomas Möller', $at('today 09:14'), ['seen' => false]);
        $w1 = $put($buero, 'Sent', 'Anna Kern', 'anna@kern-design.example', 'Weihnachtsfeier im Team?', 'Sollen wir die Weihnachtsfeier dieses Jahr am 18. Dezember machen?', $at('yesterday 17:10'), ['to' => [['name' => 'Team', 'addr' => 'team@kern-design.example']]]);
        $w2 = $put($buero, 'INBOX', 'Clara Weiß', 'clara@kern-design.example', 'Re: Weihnachtsfeier im Team?', 'Ja! Aber bitte erst ab 17 Uhr 😊', $at('yesterday 17:40'), ['re' => $w1['messageId']]);
        $put($buero, 'INBOX', 'Ben Roth', 'ben@kern-design.example', 'Re: Weihnachtsfeier im Team?', 'Klingt gut, ich frag beim Restaurant nach. Ich trag es schon mal in meinen Kalender ein.', $at('today 08:02'), ['seen' => false, 're' => $w2['messageId']]);
        $put($buero, 'INBOX', 'Hosting-Anbieter', 'rechnung@hosting.example', 'Ihre Rechnung Dezember', 'Sehr geehrte Frau Kern,<br><br>anbei Ihre Rechnung für Dezember und die Leistungsübersicht für 2027.<br><br>Mit freundlichen Grüßen<br>Ihr Hosting-Anbieter', $at('-3 days 16:20'), ['seen' => false, 'att' => [$pdf('Rechnung-2026-12.pdf'), $pdf('Leistungsübersicht-2027.pdf')]]);
        $put($buero, 'INBOX', 'Druckerei Lang', 'auftrag@druckerei-lang.example', 'Druckfreigabe bestätigt', 'Ihr Auftrag geht am Freitag in den Druck. Die Lieferung folgt in der Woche darauf.', $at('-4 days 11:05'));
        $put($buero, 'INBOX', 'Paketdienst', 'noreply@paket.example', 'Ihre Sendung wurde zugestellt', 'Ihre Sendung wurde zugestellt.', $at('-5 days 14:12'));
        $put($buero, 'Drafts', 'Anna Kern', 'anna@kern-design.example', 'Angebot Webseite', 'Guten Tag Herr Möller, anbei unser Angebot für die neue Webseite.', $at('yesterday 12:00'), ['to' => [['name' => 'Thomas Möller', 'addr' => 't.moeller@moeller-bau.example']]]);
        $put($buero, 'Sent', 'Anna Kern', 'anna@kern-design.example', 'Druckfreigabe Flyer', 'Guten Tag, die Daten für die Flyer sind freigegeben.', $at('-5 days 10:00'), ['to' => [['name' => 'Druckerei Lang', 'addr' => 'auftrag@druckerei-lang.example']]]);
        $put($buero, 'Archive', 'Steuerbüro Weber', 'kanzlei@steuer-weber.example', 'Jahresabschluss 2025', 'Sehr geehrte Frau Kern, anbei der Jahresabschluss 2025.', $at('-50 days 09:00'));
        $put($buero, 'Junk', 'Gewinnspiel', 'gewinn@spam.example', 'Sie haben gewonnen!', 'Herzlichen Glückwunsch, klicken Sie hier, um Ihren Preis abzuholen.<br><img src="https://spam.example/preis.png">', $at('-4 days 03:00'));
        $put($buero, 'Trash', 'Newsletter', 'news@shop.example', 'Angebote der Woche', 'Diese Woche alles zum halben Preis.', $at('-5 days 06:00'));
        foreach (['Rechnungen', 'Kunden', 'Kunden/Möller Bau', 'Messe 2027'] as $f) {
            $this->demo->createFolder($buero, $f);
        }
        $put($buero, 'Rechnungen', 'Hosting-Anbieter', 'rechnung@hosting.example', 'Rechnung November', 'Sehr geehrte Frau Kern, anbei Ihre Rechnung für November.', $at('-33 days 16:00'), ['att' => [$pdf('Rechnung-2026-11.pdf')]]);
        $put($buero, 'Rechnungen', 'Telefonanbieter', 'rechnung@telefon.example', 'Ihre Rechnung', 'Ihre Rechnung für Oktober steht bereit.', $at('-60 days 08:00'));
        $put($buero, 'Kunden/Möller Bau', 'Thomas Möller', 't.moeller@moeller-bau.example', 'Feedback zum Entwurf', 'Hallo Frau Kern, der Entwurf gefällt uns gut. Zwei kleine Wünsche hätten wir noch.', $at('-40 days 10:00'));
        unset($tm);

        $put($privat, 'INBOX', 'Hausverwaltung', 'service@hausverwaltung.example', 'Ablesung der Heizkosten', 'Guten Tag,<br><br>am 16. Januar werden die Heizkostenzähler abgelesen. Bitte sorgen Sie dafür, dass die Wohnung zugänglich ist.', $at('today 07:30'), ['seen' => false]);
        $put($privat, 'INBOX', 'Bank', 'info@bank.example', 'Kontoauszug November', 'Ihr Kontoauszug steht im Online-Banking bereit.', $at('-3 days 06:00'));
        foreach (['Wohnung', 'Versicherungen'] as $f) {
            $this->demo->createFolder($privat, $f);
        }

        $state = function (MailAccount $a, array $m, string $status, ?Member $by, string $since, ?Member $writes = null, ?Member $doneBy = null): MailThreadState {
            $s = new MailThreadState($a, \App\Mail\Threads::key($m));
            $s->set($status, $by, $doneBy ?? $by, new \DateTimeImmutable($since));
            if (null !== $writes) {
                $s->lock($writes);
            }
            $this->em->persist($s);

            return $s;
        };
        $put($info, 'INBOX', 'Lisa Hoffmann', 'lisa@cafe-hoffmann.example', 'Anfrage Logo und Speisekarte', 'Guten Tag,<br><br>wir eröffnen im Frühjahr ein Café und suchen jemanden für Logo und Speisekarte. Hätten Sie im Januar Zeit für ein erstes Gespräch?<br><br>Viele Grüße<br>Lisa Hoffmann', $at('today 10:05'), ['seen' => false]);
        $pk = $put($info, 'INBOX', 'Peter Klein', 'p.klein@klein-gmbh.example', 'Frage zur Rechnung 2026-118', 'Hallo,<br><br>auf der Rechnung 2026-118 fehlt unsere Bestellnummer. Könnten Sie die Rechnung bitte neu ausstellen?<br><br>Danke und Gruß<br>Peter Klein', $at('today 09:40'));
        $state($info, $pk, 'work', $ben, 'today 09:45', $ben);
        $sw = $put($info, 'INBOX', 'Stefan Wolf', 'wolf@wolf-steuer.example', 'Visitenkarten falsch gedruckt', 'Guten Tag,<br><br>bei den Visitenkarten ist die Telefonnummer falsch. Wie gehen wir jetzt vor?<br><br>Stefan Wolf', $at('yesterday 15:12'));
        $state($info, $sw, 'work', $eva, 'yesterday 16:05');
        $ms = $put($info, 'INBOX', 'Möbelhaus Sommer', 'marketing@sommer-moebel.example', 'Termin für das Fotoshooting', 'Hallo zusammen,<br><br>passt Ihnen nächste Woche ein Termin für das Fotoshooting in unserer Ausstellung?', $at('yesterday 14:02'));
        $reply = $put($info, 'Sent', 'Ben Roth · Kern Design', 'info@kern-design.example', 'Re: Termin für das Fotoshooting', 'Hallo,<br><br>gern, dann am Dienstag um 10 Uhr bei Ihnen. Wir bringen alles mit.<br><br>Viele Grüße<br>Ben Roth', $at('yesterday 16:40'), ['re' => $ms['messageId'], 'to' => [['name' => 'Möbelhaus Sommer', 'addr' => 'marketing@sommer-moebel.example']]]);
        $this->em->persist(new \App\Entity\MailSentBy($info, $reply['messageId'], $ben));
        $state($info, $ms, 'work', $ben, 'yesterday 15:30');
        $kv = $put($info, 'Archive', 'Kathrin Vogel', 'k.vogel@example.de', 'Danke für die schnelle Hilfe', 'Hallo, vielen Dank, die Dateien sind angekommen.', $at('-3 days 09:00'));
        $state($info, $kv, 'done', $anna, '-3 days 10:15', null, $eva);
        $mine = $put($info, 'INBOX', 'Andrea Sommer', 'a.sommer@example.de', 'Bestellung Einladungskarten', 'Guten Tag,<br><br>wir brauchen 80 Einladungskarten bis Ende Januar. Geht das?<br><br>Andrea Sommer', $at('yesterday 11:20'));
        $state($info, $mine, 'work', $anna, 'yesterday 12:00');
        $priv = $put($info, 'INBOX', 'Jens Krüger', 'j.krueger@example.de', 'Anfrage', 'Hallo,<br><br>was kostet ein neues Logo ungefähr?<br><br>Jens Krüger', $at('yesterday 09:15'));
        unset($priv);
        $privat->setUnread(1);
        $info->setUnread(2);
        $benBuero->setUnread(1);

        $put($benBuero, 'INBOX', 'Thomas Möller', 't.moeller@moeller-bau.example', 'Fotos für die Referenzseite', 'Hallo Herr Roth,<br><br>anbei kommen die Fotos nächste Woche.', $at('today 08:30'), ['seen' => false]);
        $this->em->flush();
    }

    /**
     * @param list<Member> $people
     */
    private function settings(array $people): void
    {
        $anna = $people[0];
        $ws = $this->em->find(\App\Entity\WorkspaceSettings::class, 1) ?? throw new \LogicException();
        $today = new \DateTimeImmutable('today');
        $first = $today->modify('first day of january this year');
        $ws->setPresenceSince($first);
        $ws->setPresenceFixed($today->modify('-1 day'));
        for ($d = $first; $d < $today; $d = $d->modify('+1 day')) {
            $n = (int) $d->format('N');
            $away = $d >= $first->modify('+82 days') && $d < $first->modify('+89 days') || $d >= $first->modify('+194 days') && $d < $first->modify('+208 days');
            if ($n < 6 && ($away || 3 === $n)) {
                $this->em->persist(new Workplace($anna, $d, $away ? 'away' : 'home'));
            }
        }
        foreach ($this->em->getRepository(MailAccount::class)->findBy(['owner' => $anna], ['id' => 'ASC']) as $i => $a) {
            foreach (0 === $i ? [['from', 'ends', '@papierhaus.example', 'Archive', true], ['subject', 'contains', 'Newsletter', 'Trash', false]] : [] as $pos => [$f, $op, $v, $to, $on]) {
                $r = new \App\Entity\MailRule($a);
                $r->setConditions([['f' => $f, 'op' => $op, 'v' => $v]]);
                $r->setTarget($to);
                $r->setPosition($pos);
                $r->setEnabled($on);
                $this->em->persist($r);
            }
        }
        $this->em->createQuery('DELETE FROM '.\App\Entity\TrustedSender::class.' t')->execute();
        foreach (['l.wolf@wolf-partner.example', 'news@druckerei-lang.example'] as $x) {
            $this->em->persist(new \App\Entity\TrustedSender($anna, $x));
        }
        $this->em->createQuery('DELETE FROM '.\App\Entity\Invitation::class.' i')->execute();
        if (\count($people) > 1 && \count($people) < Member::MAX_PEOPLE) {
            $this->em->persist(new \App\Entity\Invitation('Lukas Wirth', 'lukas', Member::COLORS[8], Member::ROLE_USER, \App\Service\Codes::token()));
        }
        $this->em->flush();
    }

    private function contacts(Member $anna, Member $ben): void
    {
        $this->em->createQuery('DELETE FROM '.\App\Entity\Contact::class.' c')->execute();
        $info = $this->em->getRepository(MailAccount::class)->findOneBy(['kind' => MailAccount::SHARED]) ?? throw new \LogicException();
        $day = static fn (string $in) => (new \DateTimeImmutable($in))->format('m-d');
        $mk = function (Member|MailAccount $book, string $addr, string $name, array $f = []): void {
            $c = $book instanceof Member ? \App\Entity\Contact::own($book, $addr, $name) : \App\Entity\Contact::ofBox($book, $addr, $name);
            foreach ($f as $k => $v) {
                $c->set($k, $v);
            }
            $this->em->persist($c);
        };
        $mk($anna, 't.moeller@moeller-bau.example', 'Thomas Möller', ['position' => 'Geschäftsführer', 'company' => 'Möller Bau GmbH', 'phone' => '0211 4711 23', 'birthday' => $day('+3 days'), 'street' => 'Industriestraße 14', 'zip' => '40599', 'city' => 'Düsseldorf', 'note' => 'Ansprechpartner für die neue Webseite']);
        $mk($anna, 'auftrag@druckerei-lang.example', 'Druckerei Lang', ['phone' => '0211 33 44 55', 'note' => 'Lieferzeit meist 5 Werktage']);
        $mk($anna, 'ben@kern-design.example', 'Ben Roth', ['birthday' => '1992-'.$day('+1 day')]);
        $mk($anna, 'clara@kern-design.example', 'Clara Weiß', ['birthday' => '1995-12-03']);
        $mk($anna, 'rechnung@hosting.example', 'Hosting-Anbieter');
        $mk($ben, 't.moeller@moeller-bau.example', 'Thomas Möller', ['phone' => '0172 555 0101']);
        $mk($info, 'lisa@cafe-hoffmann.example', 'Lisa Hoffmann', ['company' => 'Café Hoffmann', 'position' => 'Inhaberin', 'city' => 'Köln']);
        $mk($info, 'marketing@sommer-moebel.example', 'Möbelhaus Sommer', ['phone' => '0221 9080 70']);
        $mk($info, 't.moeller@moeller-bau.example', 'Thomas Möller', ['company' => 'Möller Bau GmbH']);
        $this->em->flush();
    }
}
