<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\Task;
use App\Tasks\Clock;

/** No federal state set: nationwide holidays only */
final class TaskTest extends WorkspaceTestCase
{
    private Member $anna;
    private Member $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->ben = $this->member('ben');
        $this->client->loginUser($this->anna);
    }

    /** @return array<string, mixed> */
    private function all(): array { return $this->api('GET', '/api/tasks'); }

    /** @param array<string, mixed> $x */
    private function add(string $title, array $x = []): int
    {
        $r = $this->api('POST', '/api/tasks', $x + ['title' => $title, 'minutes' => 60] + (isset($x['team']) ? ['newProject' => 'Allgemein'] : []));
        self::assertSame(200, $this->httpStatus(), (string) json_encode($r));

        return $r['id'];
    }

    /** @param array<string, mixed> $x */
    private function own(string $title, array $x = []): int { return $this->add($title, $x); }

    /** @param array<string, mixed> $b */
    private function fails(string $say, string $method, string $url, array $b = [], int $status = 409): void
    {
        $r = $this->api($method, $url, $b);
        self::assertSame($status, $this->httpStatus(), (string) json_encode($r));
        self::assertStringContainsString($say, $r['error'] ?? '');
    }

    /** @return list<array<string, mixed>> */
    private function slots(string $from, string $to): array
    {
        return $this->ok('GET', "/api/calendar?from=$from&to=$to")['slots'];
    }

    /** @return list<string> "day start title" with ✓ and ↩ */
    private function plan(string $from = '2027-01-11', string $to = '2027-01-25'): array
    {
        return array_map(static fn ($s) => substr($s['day'], 8).' '.sprintf('%d:%02d', intdiv($s['start'], 60), $s['start'] % 60).' '.$s['title'].($s['done'] ? ' ✓' : '').($s['missed'] ? ' ↩' : ''), $this->slots($from, $to));
    }

    /** @param list<array<string, mixed>> $list @return list<string> */
    private function titles(array $list): array { return array_column($list, 'title'); }

    public function testCreateNeedsTitleAndKnownDuration(): void
    {
        $this->fails('Titel', 'POST', '/api/tasks', ['title' => '  ', 'minutes' => 30, 'team' => true, 'newProject' => 'Allgemein'], 422);
        $this->fails('Dauer', 'POST', '/api/tasks', ['title' => 'A', 'team' => true, 'newProject' => 'Allgemein'], 422);
        $this->fails('Dauer', 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 300, 'team' => true, 'newProject' => 'Allgemein'], 422);
        $this->fails('wiederholen', 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'team' => true, 'newProject' => 'Allgemein', 'repeat' => 'weekly'], 422);
        $this->fails('wiederholen', 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'repeat' => 'hourly'], 422);
        self::assertSame([], $this->all()['team']);

        $this->add('Alt', ['team' => true]);
        $this->add('Neu', ['team' => true, 'private' => true, 'note' => 'Text']);
        $l = $this->all()['team'];
        self::assertSame(['Neu', 'Alt'], $this->titles($l));
        self::assertSame([null, false, 'Text', 60], [$l[0]['who'], $l[0]['private'], $l[0]['note'], $l[0]['minutes']]);
    }

    public function testEveryoneEditsTheBacklog(): void
    {
        $id = $this->add('Angebot', ['team' => true, 'note' => 'Alt']);
        $this->client->loginUser($this->ben);
        $l = $this->ok('PATCH', "/api/tasks/$id", ['title' => 'Angebot Möller', 'note' => '', 'minutes' => 150])['team'];
        self::assertSame(['Angebot Möller', '', 150, null], [$l[0]['title'], $l[0]['note'], $l[0]['minutes'], $l[0]['who']]);
        self::assertSame([], $this->ok('DELETE', "/api/tasks/$id")['team']);
        $this->client->loginUser($this->anna);
        $this->fails('gibt es nicht mehr', 'PATCH', "/api/tasks/$id", ['title' => 'Zu spät'], 404);
        $this->ok('PUT', '/api/account/language', ['language' => 'en']);
        $this->fails('no longer exists', 'POST', "/api/tasks/$id/move", ['who' => $this->ben->getId()]);
    }

    public function testOwnTasksStayWithTheirPerson(): void
    {
        $id = $this->own('Bahnkarte');
        $this->client->loginUser($this->ben);
        $a = $this->all();
        self::assertSame([[], []], [$a['team'], $a['own']]);
        foreach ([['PATCH', ''], ['DELETE', ''], ['POST', '/check'], ['PUT', '/slot']] as [$m, $u]) {
            $this->api($m, "/api/tasks/$id$u", ['title' => 'Meins', 'day' => '2027-01-12', 'start' => 540]);
            self::assertSame(404, $this->httpStatus(), "$m $u");
        }
        $this->fails('gibt es nicht mehr', 'POST', "/api/tasks/$id/move", ['who' => $this->ben->getId()]);
        self::assertNotNull($this->em()->find(Task::class, $id));
    }

    public function testStrangersGetNothing(): void
    {
        $id = $this->add('Intern', ['team' => true]);
        $this->client->getCookieJar()->clear();
        foreach ([['GET', ''], ['POST', ''], ['PATCH', "/$id"], ['DELETE', "/$id"], ['POST', "/$id/move"], ['POST', "/$id/check"], ['PUT', "/$id/slot"], ['POST', '/sprint/start']] as [$m, $u]) {
            $r = $this->api($m, '/api/tasks'.$u, []);
            self::assertNotSame(200, $this->httpStatus(), "$m $u");
            self::assertStringNotContainsString('Intern', (string) json_encode($r));
        }
    }

    public function testDistributeAndSort(): void
    {
        [$a, $b, $c] = [$this->add('A', ['team' => true]), $this->add('B', ['team' => true]), $this->add('C', ['team' => true])];
        self::assertSame(['C', 'B', 'A'], $this->titles($this->all()['team']));
        self::assertSame(['A', 'C', 'B'], $this->titles($this->ok('POST', "/api/tasks/$a/move", ['before' => $c])['team']));
        $this->client->loginUser($this->ben);
        $r = $this->ok('POST', "/api/tasks/$a/move", ['who' => $this->anna->getId()]);
        self::assertSame(['C', 'B', 'A'], $this->titles($r['team']));
        self::assertSame([null, null, $this->anna->getId()], array_column($r['team'], 'who'));
        self::assertNull($this->ok('POST', "/api/tasks/$a/move")['team'][2]['who']);
        $this->fails('Person', 'POST', "/api/tasks/$b/move", ['who' => 9999]);
        $this->ok('POST', "/api/tasks/$a/move", ['who' => $this->ben->getId()]);
        self::assertSame(['C', 'A', 'B'], $this->titles($this->ok('POST', "/api/tasks/$a/move", ['who' => null, 'before' => $b])['team']));
        $this->client->loginUser($this->anna);
        self::assertSame(['C', 'A', 'B'], $this->titles($this->all()['team']));
    }

    public function testRunningSprintLocksPlanning(): void
    {
        $this->fails('Verteile zuerst', 'POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $a = $this->add('Flyer', ['team' => true]);
        $b = $this->add('Backlog', ['team' => true]);
        $this->fails('zuerst den Sprint', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540] + $this->give($a, $this->anna));
        $this->fails('eine oder zwei', 'POST', '/api/tasks/sprint/start', ['weeks' => 3]);

        $s = $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1])['sprint'];
        self::assertSame([1, true, '2027-01-11', '2027-01-15', false, 5], [$s['n'], $s['running'], $s['start'], $s['end'], $s['over'], \count($s['days'])]);
        $this->fails('läuft schon', 'POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        foreach ([$a, $b] as $id) {
            $this->fails('läuft schon', 'PATCH', "/api/tasks/$id", ['title' => 'Anders']);
            $this->fails('läuft schon', 'DELETE', "/api/tasks/$id");
            $this->fails('läuft schon', 'POST', "/api/tasks/$id/move", ['who' => $this->ben->getId()]);
        }
        $n = $this->add('Dringend', ['team' => true]);
        $l = array_column($this->all()['team'], null, 'id');
        self::assertSame([true, false, false], [$l[$a]['inSprint'], $l[$b]['inSprint'], $l[$n]['inSprint']]);

        $this->client->loginUser($this->ben);
        $this->fails('nicht deine', 'POST', "/api/tasks/$a/check", ['done' => true]);
        $this->fails('nicht deine', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        $this->client->loginUser($this->anna);
        $this->fails('nicht deine', 'POST', "/api/tasks/$b/check", ['done' => true]);
        self::assertTrue(array_column($this->ok('POST', "/api/tasks/$a/check", ['done' => true])['team'], null, 'id')[$a]['done']);
        self::assertFalse(array_column($this->ok('POST', "/api/tasks/$a/check", ['done' => false])['team'], null, 'id')[$a]['done']);
    }

    public function testAnyoneStartsOnce(): void
    {
        $a = $this->add('Flyer', ['team' => true]);
        $this->give($a, $this->anna);
        self::assertSame(['1' => ['start' => '2027-01-11', 'end' => '2027-01-15'], '2' => ['start' => '2027-01-11', 'end' => '2027-01-22']], $this->all()['sprint']['next']);
        $this->client->loginUser($this->ben);
        $s = $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 2])['sprint'];
        self::assertSame([1, 2, '2027-01-22'], [$s['n'], $s['weeks'], $s['end']]);
        $this->client->loginUser($this->anna);
        $this->fails('läuft schon', 'POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        self::assertSame([true, 2], [$this->all()['sprint']['running'], $this->all()['sprint']['weeks']]);
    }

    /** @return array<string, mixed> */
    private function give(int $task, Member $m): array
    {
        $this->ok('POST', "/api/tasks/$task/move", ['who' => $m->getId()]);

        return [];
    }

    public function testPeriodCountsWeekdaysWithoutHolidays(): void
    {
        $sprints = static::getContainer()->get(\App\Tasks\Sprints::class);
        $p = static fn (string $from, int $w) => array_map(static fn ($d) => $d->format('Y-m-d'), $sprints->period(new \DateTimeImmutable($from), $w));
        self::assertSame(['2027-01-11', '2027-01-15'], $p('2027-01-11', 1), 'Monday to Friday');
        self::assertSame(['2027-01-14', '2027-01-20'], $p('2027-01-14', 1), 'Thursday to Wednesday');
        self::assertSame(['2027-01-11', '2027-01-22'], $p('2027-01-11', 2));
        self::assertSame(['2027-01-18', '2027-01-22'], $p('2027-01-16', 1), 'Saturday: from Monday');
        self::assertSame(['2027-03-22', '2027-03-25'], $p('2027-03-22', 1), 'Good Friday at the end: one day earlier');
        self::assertSame(['2027-03-30', '2027-04-02'], $p('2027-03-29', 1), 'Easter Monday at the beginning');
    }

    public function testAbortKeepsDistributionAndNumber(): void
    {
        [$a, $b] = [$this->add('Offen', ['team' => true]), $this->add('Fertig', ['team' => true])];
        $this->give($a, $this->anna);
        $this->give($b, $this->anna);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        $this->ok('PUT', "/api/tasks/$b/slot", ['day' => '2027-01-11', 'start' => 600]);
        $this->ok('POST', "/api/tasks/$b/check", ['done' => true]);

        $this->client->loginUser($this->ben);
        $r = $this->ok('POST', '/api/tasks/sprint/abort');
        self::assertSame([1, false], [$r['sprint']['n'], $r['sprint']['running']]);
        self::assertSame([['Offen', $this->anna->getId(), 0]], array_map(static fn ($t) => [$t['title'], $t['who'], $t['open']], $r['team']));
        self::assertSame([], $r['history']);
        $this->fails('schon beendet', 'POST', '/api/tasks/sprint/abort');
        $this->client->loginUser($this->anna);
        self::assertSame(['11 10:00 Fertig ✓'], $this->plan());
        self::assertSame(1, $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 2])['sprint']['n']);
    }

    public function testAnyoneAbortsAndOwnTasksStay(): void
    {
        $a = $this->add('Flyer', ['team' => true]);
        $this->give($a, $this->anna);
        $own = $this->own('Bahnkarte');
        $this->ok('PUT', "/api/tasks/$own/slot", ['day' => '2027-01-13', 'start' => 600]);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        self::assertSame(['12 9:00 Flyer', '13 10:00 Bahnkarte'], $this->plan());
        $this->client->loginUser($this->ben);
        $r = $this->ok('POST', '/api/tasks/sprint/abort');
        self::assertSame([false, 1, []], [$r['sprint']['running'], $r['sprint']['n'], $r['history']]);
        self::assertSame([$this->anna->getId()], array_column($r['team'], 'who'));
        $this->fails('schon beendet', 'POST', '/api/tasks/sprint/abort');
        $this->client->loginUser($this->anna);
        self::assertSame(['13 10:00 Bahnkarte'], $this->plan());
    }

    public function testCloseCarriesOverAndCounts(): void
    {
        [$x, $a, $b] = [$this->add('Backlog', ['team' => true]), $this->add('Bleibt', ['team' => true]), $this->add('Fertig', ['team' => true])];
        foreach ([1, 2, 3] as $round) {
            Clock::set('2027-01-'.(4 + 7 * $round).' 09:00');
            $this->give($a, $this->anna);
            if (1 === $round) {
                $this->give($b, $this->ben);
            }
            $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
            $this->fails('letzten Tag', 'POST', '/api/tasks/sprint/close');
            $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-'.(4 + 7 * $round), 'start' => 540]);
            if (1 === $round) {
                $this->client->loginUser($this->ben);
                $this->ok('POST', "/api/tasks/$b/check", ['done' => true]);
                $this->client->loginUser($this->anna);
            }
            Clock::set('2027-01-'.(8 + 7 * $round).' 15:00');
            self::assertTrue($this->all()['sprint']['over']);
            $r = $this->ok('POST', '/api/tasks/sprint/close');
            self::assertSame(['Bleibt', 'Backlog'], $this->titles($r['team']), 'What is open comes first');
            self::assertSame([null, $this->anna->getId(), $round], [$r['team'][0]['who'], $r['team'][0]['last'], $r['team'][0]['open']]);
        }
        self::assertSame([['n' => 1, 'done' => 1, 'open' => 1], ['n' => 2, 'done' => 0, 'open' => 1], ['n' => 3, 'done' => 0, 'open' => 1]], $r['history']);
        self::assertSame(4, $r['sprint']['n']);
        self::assertSame($x, $r['team'][1]['id']);
        $this->client->loginUser($this->ben);
        $this->fails('läuft nicht mehr', 'POST', "/api/tasks/$b/check", ['done' => false]);
    }

    public function testPlaceTaskInTheWeek(): void
    {
        $a = $this->own('A');
        $b = $this->own('B', ['minutes' => 30]);
        self::assertSame(['B', 'A'], $this->titles($this->all()['own']));
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        $this->ok('PUT', "/api/tasks/$b/slot", ['day' => '2027-01-12', 'start' => 525]);
        self::assertSame(['12 9:00 A', '12 10:00 B'], $this->plan());
        self::assertSame([], $this->all()['own']);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-13', 'start' => 480, 'minutes' => 90]);
        self::assertSame(['12 10:00 B', '13 8:00 A'], $this->plan());
        self::assertSame(90, $this->slots('2027-01-13', '2027-01-14')[0]['minutes']);
        self::assertSame(60, $this->ok('PUT', "/api/tasks/$a/slot", [])['own'][0]['minutes'], 'back to the bar');

        $this->fails('vorbei', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-10', 'start' => 540]);
        $this->fails('zwei Wochen', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-26', 'start' => 540]);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-25', 'start' => 540]);
        $this->fails('Uhrzeit', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 541]);
        $this->fails('Uhrzeit', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540, 'minutes' => 500]);
        $this->fails('kein Platz', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 1425]);
        $this->fails('Ungültiger Tag', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-02-31', 'start' => 540], 422);
    }

    public function testSprintTasksEndWithTheSprint(): void
    {
        $a = $this->add('Flyer', ['team' => true]);
        $this->give($a, $this->anna);
        self::assertSame([$a], array_column($this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1])['todo'], 'id'));
        $this->fails('So lange', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-16', 'start' => 540]);
        self::assertSame([], $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-15', 'start' => 540])['todo']);
    }

    public function testMissedTaskComesBack(): void
    {
        $a = $this->own('Rechnung');
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-11', 'start' => 540]);
        Clock::set('2027-01-12 08:00');
        self::assertSame(['11 9:00 Rechnung ↩'], $this->plan());
        self::assertSame([true], array_column($this->all()['own'], 'back'));
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-13', 'start' => 600]);
        self::assertSame(['11 9:00 Rechnung ↩', '13 10:00 Rechnung'], $this->plan());
        $this->ok('POST', "/api/tasks/$a/check", ['done' => true]);
        self::assertSame(['11 9:00 Rechnung ↩', '13 10:00 Rechnung ✓'], $this->plan());
        Clock::set('2027-01-20 08:00');
        self::assertSame(['11 9:00 Rechnung ↩', '13 10:00 Rechnung ✓'], $this->plan());
        self::assertSame([], $this->all()['own']);
        $this->fails('vorbei', 'POST', "/api/tasks/$a/check", ['done' => false]);
    }

    public function testCheckInTheTrayStaysUntilTheEndOfTheDay(): void
    {
        $a = $this->own('Kurz');
        self::assertSame([true], array_column($this->ok('POST', "/api/tasks/$a/check", ['done' => true])['own'], 'done'));
        self::assertSame([false], array_column($this->ok('POST', "/api/tasks/$a/check", ['done' => false])['own'], 'done'));
        $this->ok('POST', "/api/tasks/$a/check", ['done' => true]);
        $this->fails('schon erledigt', 'PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        Clock::set('2027-01-12 00:01');
        self::assertSame([], $this->all()['own']);
    }

    public function testRoutine(): void
    {
        $r = $this->own('Belege', ['repeat' => 'weekly', 'minutes' => 30]);
        self::assertSame([false], array_column($this->all()['own'], 'planned'));
        $this->fails('zuerst ein', 'POST', "/api/tasks/$r/check", ['done' => true]);
        $this->ok('PUT', "/api/tasks/$r/slot", ['day' => '2027-01-12', 'start' => 600]);
        self::assertSame(['12 10:00 Belege', '19 10:00 Belege', '26 10:00 Belege'], $this->plan('2027-01-11', '2027-02-01'));
        self::assertSame([], $this->all()['own']);

        $x = $this->ok('PUT', "/api/tasks/$r/slot", ['occ' => '2027-01-12'])['own'];
        self::assertSame([['2027-01-12', false]], array_map(static fn ($t) => [$t['occ'], $t['back']], $x));
        $this->ok('PUT', "/api/tasks/$r/slot", ['occ' => '2027-01-12', 'day' => '2027-01-14', 'start' => 480]);
        self::assertSame(['14 8:00 Belege', '19 10:00 Belege'], $this->plan());
        $this->ok('POST', "/api/tasks/$r/check", ['occ' => '2027-01-12', 'done' => true]);
        self::assertSame(['14 8:00 Belege ✓', '19 10:00 Belege'], $this->plan());
        $this->fails('nicht mehr', 'POST', "/api/tasks/$r/check", ['occ' => '2027-01-13', 'done' => true]);

        Clock::set('2027-01-21 08:00');
        self::assertSame([['2027-01-19', true]], array_map(static fn ($t) => [$t['occ'], $t['back']], $this->all()['own']));
        self::assertSame(['14 8:00 Belege ✓', '19 10:00 Belege ↩'], $this->plan());
        Clock::set('2027-01-26 08:00');
        self::assertSame([], $this->all()['own']);
        Clock::set('2027-01-27 08:00');
        self::assertSame(['2027-01-26'], array_column($this->all()['own'], 'occ'), 'once at most');
    }

    public function testRoutineChangesOnlyTheFuture(): void
    {
        $r = $this->own('Ablage', ['repeat' => 'daily']);
        $this->fails('nur an Arbeitstagen', 'PUT', "/api/tasks/$r/slot", ['day' => '2027-01-16', 'start' => 480]);
        $this->ok('PUT', "/api/tasks/$r/slot", ['day' => '2027-01-11', 'start' => 480]);
        $this->ok('POST', "/api/tasks/$r/check", ['occ' => '2027-01-11', 'done' => true]);
        Clock::set('2027-01-13 08:00');
        $this->ok('PATCH', "/api/tasks/$r", ['occ' => '2027-01-14', 'day' => '2027-01-14', 'start' => 600, 'minutes' => 30]);
        self::assertSame(['11 8:00 Ablage ✓', '12 8:00 Ablage ↩', '13 10:00 Ablage', '14 10:00 Ablage', '15 10:00 Ablage'], $this->plan('2027-01-11', '2027-01-18'));
        self::assertSame([60, 60, 30, 30, 30], array_column($this->slots('2027-01-11', '2027-01-18'), 'minutes'));

        $n = $this->ok('PATCH', "/api/tasks/$r", ['repeat' => '', 'occ' => '2027-01-14'])['id'];
        self::assertNotSame($r, $n);
        self::assertSame(['11 8:00 Ablage ✓', '12 8:00 Ablage ↩', '14 10:00 Ablage'], $this->plan('2027-01-11', '2027-02-11'));
        self::assertSame([], $this->all()['own']);
        $this->ok('DELETE', "/api/tasks/$r");
        self::assertSame(['14 10:00 Ablage'], $this->plan('2027-01-11', '2027-02-11'));
    }

    public function testMonthlyFallsOnTheLastDay(): void
    {
        Clock::set('2027-01-20 09:00');
        $r = $this->own('Miete', ['repeat' => 'monthly', 'private' => true]);
        $this->ok('PUT', "/api/tasks/$r/slot", ['day' => '2027-01-31', 'start' => 540]);
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], array_column($this->slots('2027-01-01', '2027-05-01'), 'day'));
    }

    public function testRoutinePausesWhileAway(): void
    {
        $r = $this->own('Post', ['repeat' => 'daily']);
        $this->ok('PUT', "/api/tasks/$r/slot", ['day' => '2027-01-11', 'start' => 540]);
        $this->api('POST', '/api/presence', ['from' => '2027-01-12', 'to' => '2027-01-13', 'kind' => 'away']);
        self::assertSame(['11 9:00 Post', '14 9:00 Post', '15 9:00 Post'], $this->plan('2027-01-11', '2027-01-18'));
        self::assertSame([$this->anna->getId() => ['2027-01-12', '2027-01-13']], $this->all()['sprint']['away']);
    }

    public function testOthersSeeTitleOrBusy(): void
    {
        $a = $this->own('Angebot', ['note' => 'geheime Notiz']);
        $b = $this->own('Arztbrief', ['private' => true]);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        $this->ok('PUT', "/api/tasks/$b/slot", ['day' => '2027-01-12', 'start' => 660]);
        $this->client->loginUser($this->ben);
        $theirs = fn (string $with) => $this->ok('GET', "/api/calendar?from=2027-01-11&to=2027-01-18&with=$with");
        self::assertSame([[], []], [$theirs('')['slots'], $theirs('')['others']]);
        $s = $theirs((string) $this->anna->getId())['others'];
        self::assertSame(['Angebot', null], array_column($s, 'title'));
        self::assertStringNotContainsString('geheim', (string) json_encode($s));
        self::assertArrayNotHasKey('task', $s[0]);

        $this->client->loginUser($this->anna);
        $this->api('PUT', '/api/settings/calendar', ['showDetails' => false]);
        $this->client->loginUser($this->ben);
        self::assertSame([null, null], array_column($theirs((string) $this->anna->getId())['others'], 'title'));
    }

    public function testOriginIsShownOnlyToReaders(): void
    {
        $em = $this->em();
        $anna = $em->find(Member::class, $this->anna->getId());
        $note = new Note($anna);
        $note->change($anna, 'Protokoll', '');
        $em->persist($note);
        $acc = new MailAccount($anna, MailAccount::PROTECTED, 'Büro', 'anna@kern-design.example', 'Anna Kern');
        $acc->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', 'anna');
        $acc->setPassword('demo');
        $em->persist($acc);
        $em->flush();
        $a = $this->add('Aus Notiz', ['team' => true, 'fromNote' => $note->getId()]);
        $b = $this->add('Aus Mail', ['team' => true, 'fromMail' => ['account' => $acc->getId(), 'message' => 'abc@example.de']]);
        $o = array_column($this->all()['team'], 'origin', 'id');
        self::assertSame([['note' => $note->getId()], ['account' => $acc->getId(), 'message' => 'abc@example.de']], [$o[$a], $o[$b]]);

        $this->client->loginUser($this->ben);
        self::assertSame([null, null], array_values(array_column($this->all()['team'], 'origin', 'id')));
        $this->fails('gibt es nicht mehr', 'POST', '/api/tasks', ['title' => 'X', 'minutes' => 15, 'fromNote' => $note->getId()]);
        $this->fails('gibt es nicht mehr', 'POST', '/api/tasks', ['title' => 'X', 'minutes' => 15, 'fromMail' => ['account' => $acc->getId(), 'message' => 'x']]);

        $this->client->loginUser($this->anna);
        $this->ok('DELETE', '/api/notes/'.$note->getId());
        self::assertNull(array_column($this->all()['team'], 'origin', 'id')[$a]);
    }

    /** The sprint stays as it is; urgent work requires aborting and assigning again */
    public function testSomeoneIsAway(): void
    {
        $a = $this->add('Katalog', ['team' => true]);
        $this->give($a, $this->ben);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->client->loginUser($this->ben);
        $this->ok('POST', '/api/presence', ['kind' => 'away', 'from' => '2027-01-12', 'to' => '2027-01-14', 'set' => true]);
        $this->client->loginUser($this->anna);
        $r = $this->all();
        self::assertSame([$this->ben->getId() => ['2027-01-12', '2027-01-13', '2027-01-14']], $r['sprint']['away']);
        self::assertSame([$this->ben->getId(), true], [$r['team'][0]['who'], $r['team'][0]['inSprint']]);
        $this->fails('läuft schon', 'POST', "/api/tasks/$a/move", ['who' => $this->anna->getId()]);
        $this->fails('nicht deine', 'POST', "/api/tasks/$a/check", ['done' => true]);
        $this->ok('POST', '/api/tasks/sprint/abort');
        $this->give($a, $this->anna);
        self::assertSame([$a], array_column($this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1])['todo'], 'id'));
    }

    public function testPlacesStayWithTheirPerson(): void
    {
        $a = $this->add('Flyer', ['team' => true]);
        $this->give($a, $this->anna);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        Clock::set('2027-01-15 09:00');
        $this->ok('POST', '/api/tasks/sprint/close');
        self::assertSame(['12 9:00 Flyer ↩'], $this->plan(), 'stays as a faint entry');
        $this->give($a, $this->ben);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        self::assertSame(['12 9:00 Flyer ↩'], $this->plan());
        $this->client->loginUser($this->ben);
        self::assertSame([], $this->plan());
        self::assertSame([['id' => $a, 'back' => false]], $this->all()['todo']);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-18', 'start' => 600]);
        self::assertSame(['18 10:00 Flyer'], $this->plan());
        $this->client->loginUser($this->anna);
        $this->ok('DELETE', '/api/admin/members/'.$this->ben->getId());
        self::assertSame(['12 9:00 Flyer ↩'], $this->plan());
    }

    public function testNextPlaceOfOwnTasks(): void
    {
        $a = $this->own('Bahnkarte');
        self::assertSame([], $this->all()['next']);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-13', 'start' => 600]);
        self::assertSame([[$a, '2027-01-13']], array_map(static fn (array $x) => [$x['task'], $x['day']], $this->all()['next']));
        $this->client->loginUser($this->ben);
        self::assertSame([], $this->all()['next']);
    }

    public function testNonsenseIsRefused(): void
    {
        $a = $this->add('A', ['team' => true]);
        $this->fails('Person', 'POST', "/api/tasks/$a/move", ['who' => [5]]);
        $this->fails('gibt es nicht mehr', 'POST', '/api/tasks', ['title' => 'X', 'minutes' => 15, 'fromMail' => ['account' => 1, 'message' => ['x']]]);
        $this->api('POST', '/api/tasks/99999999999999999999/check', []);
        self::assertSame(404, $this->httpStatus());
    }

    public function testSoloThenTeam(): void
    {
        $this->ok('DELETE', '/api/admin/members/'.$this->ben->getId());
        $a = $this->add('Angebot', ['team' => true]);
        $this->add('Später', ['team' => true]);
        $this->give($a, $this->anna);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->ok('POST', "/api/tasks/$a/check", ['done' => true]);
        $cleo = $this->member('cleo');
        $this->client->loginUser($cleo);
        $r = $this->all();
        self::assertTrue($r['sprint']['running']);
        self::assertSame([['Später', null, false], ['Angebot', $this->anna->getId(), true]], array_map(static fn (array $t) => [$t['title'], $t['who'], $t['done']], $r['team']));
        self::assertSame([[], [], []], [$r['own'], $r['todo'], $r['next']]);
    }

    public function testLeavingTheTeam(): void
    {
        [$x, $a, $b] = [$this->add('Backlog', ['team' => true]), $this->add('Offen', ['team' => true]), $this->add('Fertig', ['team' => true])];
        $this->give($a, $this->ben);
        $this->give($b, $this->ben);
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->client->loginUser($this->ben);
        $own = $this->own('Bens');
        $this->ok('POST', '/api/notes', ['title' => 'Bens Notiz']);
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => '2027-01-12', 'start' => 540]);
        $this->ok('POST', "/api/tasks/$b/check", ['done' => true]);

        $this->client->loginUser($this->anna);
        $this->ok('DELETE', '/api/admin/members/'.$this->ben->getId());
        $l = $this->all()['team'];
        self::assertSame(['Offen', 'Backlog', 'Fertig'], $this->titles($l));
        self::assertSame([null, false], [$l[0]['who'], $l[0]['inSprint']]);
        $this->em()->clear();
        self::assertNull($this->em()->find(Task::class, $own));
        Clock::set('2027-01-15 09:00');
        self::assertSame([['n' => 1, 'done' => 1, 'open' => 0]], $this->ok('POST', '/api/tasks/sprint/close')['history']);
    }

    public function testPlannedTasksBlockBookings(): void
    {
        $day = (new \DateTimeImmutable('today'))->modify('+3 days');
        Clock::set(null);
        $a = $this->own('Konzept');
        $this->ok('PUT', "/api/tasks/$a/slot", ['day' => $day->format('Y-m-d'), 'start' => 600]);
        $busy = static::getContainer()->get(\App\Calendar\Booking::class)->busy($this->em()->find(Member::class, $this->anna->getId()), $day, $day->modify('+1 day'));
        self::assertEquals([[$day->modify('+10 hours'), $day->modify('+11 hours'), 0]], $busy);
    }
}
