<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Cron\CronRunner;
use App\Entity\Member;
use App\Tasks\Clock;

final class ProjectTest extends WorkspaceTestCase
{
    private Member $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($this->anna);
    }

    /** @param array<string, mixed> $x @return array<string, mixed> */
    private function add(string $title, array $x): array { return $this->ok('POST', '/api/tasks', $x + ['title' => $title, 'minutes' => 60, 'team' => true]); }

    /** @return array<string, int> name => ID */
    private function projects(string $list = 'projects'): array { return array_column($this->ok('GET', '/api/tasks')[$list], 'id', 'name'); }

    public function testTeamTasksNeedAProject(): void
    {
        $this->refused(422, 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'team' => true], 'Projekt');
        $this->refused(409, 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'team' => true, 'project' => 99], 'gibt es nicht mehr');
        $this->refused(422, 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'team' => true, 'newProject' => '  '], 'Namen');
        self::assertSame([[], []], [$this->projects(), $this->ok('GET', '/api/tasks')['team']], 'Nothing half-done remains');
        $r = $this->add('Startseite', ['newProject' => 'Neue  Website']);
        self::assertSame(['Neue Website'], array_keys($this->projects()));
        $r = $this->add('Impressum', ['newProject' => 'neue website']);
        self::assertCount(1, $r['projects']);
        self::assertSame([$r['projects'][0]['id']], array_values(array_unique(array_column($r['team'], 'project'))));
        $t = $r['team'][0]['id'];
        $r = $this->ok('PATCH', "/api/tasks/$t", ['newProject' => 'Messe']);
        self::assertSame($this->projects()['Messe'], $r['team'][0]['project']);
        self::assertSame($this->projects()['Messe'], $this->ok('PATCH', "/api/tasks/$t", ['title' => 'Stand'])['team'][0]['project']);
        self::assertCount(2, array_unique(array_column($r['projects'], 'color')));
        $this->ok('POST', '/api/tasks', ['title' => 'Bahnkarte', 'minutes' => 30, 'project' => $this->projects()['Messe']]);
        self::assertNull($this->ok('GET', '/api/tasks')['own'][0]['project']);
    }

    public function testRenameAndColor(): void
    {
        $this->ok('POST', '/api/tasks/projects', ['name' => 'Alt']);
        $this->ok('POST', '/api/tasks/projects', ['name' => 'Messe']);
        $id = $this->projects()['Alt'];
        $before = array_column($this->ok('GET', '/api/tasks')['projects'], 'color', 'id')[$id];
        $this->ok('PATCH', "/api/tasks/projects/$id", ['name' => 'Neu', 'color' => true]);
        self::assertSame(['Messe', 'Neu'], array_keys($this->projects()));
        self::assertNotSame($before, array_column($this->ok('GET', '/api/tasks')['projects'], 'color', 'id')[$id]);
        $this->refused(422, 'PATCH', "/api/tasks/projects/$id", ['name' => 'messe'], 'gibt es schon');
        self::assertSame(['Messe', 'Neu'], array_keys($this->projects()));
    }

    public function testArchiveKeepsTasksAndGivesThemBack(): void
    {
        $t = $this->add('Startseite', ['newProject' => 'Website'])['id'];
        $this->add('Stand', ['newProject' => 'Messe']);
        $this->ok('POST', "/api/tasks/$t/move", ['who' => $this->anna->getId()]);
        $id = $this->projects()['Website'];
        $r = $this->ok('DELETE', "/api/tasks/projects/$id");
        self::assertSame(['Stand'], array_column($r['team'], 'title'));
        self::assertSame([['Website', '2027-07-11', 1]], array_map(static fn ($p) => [$p['name'], $p['until'], $p['tasks']], $r['archive']));
        $this->refused(409, 'POST', '/api/tasks', ['title' => 'A', 'minutes' => 30, 'team' => true, 'project' => $id]);
        $this->refused(409, 'POST', '/api/tasks/sprint/start', ['weeks' => 1], 'Verteile');
        $r = $this->ok('PATCH', "/api/tasks/projects/$id", ['restore' => true]);
        self::assertSame([$this->anna->getId()], array_values(array_filter(array_column($r['team'], 'who'))), 'The distribution stays');
        self::assertSame([], $r['archive']);
    }

    public function testRunningSprintProtectsItsProjects(): void
    {
        $t = $this->add('Startseite', ['newProject' => 'Website'])['id'];
        $this->add('Stand', ['newProject' => 'Messe']);
        $this->ok('POST', "/api/tasks/$t/move", ['who' => $this->anna->getId()]);
        $rest = $this->add('Flyer', ['newProject' => 'Druck'])['id'];
        $this->ok('POST', "/api/tasks/$rest/move", ['who' => $this->anna->getId()]);
        $druck = $this->projects()['Druck'];
        $this->ok('DELETE', "/api/tasks/projects/$druck");
        $this->ok('POST', '/api/tasks/sprint/start', ['weeks' => 1]);
        $this->refused(409, 'DELETE', '/api/tasks/projects/'.$this->projects()['Website'], [], 'laufenden Sprint');
        $this->ok('DELETE', '/api/tasks/projects/'.$this->projects()['Messe']);
        $r = $this->ok('PATCH', "/api/tasks/projects/$druck", ['restore' => true]);
        self::assertSame([null], array_column(array_filter($r['team'], static fn ($x) => 'Flyer' === $x['title']), 'who'));
    }

    public function testGoneAfterSixMonths(): void
    {
        Clock::set('2027-08-31 09:00');
        $this->add('Alt', ['newProject' => 'Vorbei']);
        $this->add('Bleibt', ['newProject' => 'Messe']);
        $this->ok('DELETE', '/api/tasks/projects/'.$this->projects()['Vorbei']);
        self::assertSame('2028-02-29', $this->ok('GET', '/api/tasks')['archive'][0]['until']);
        Clock::set('2028-02-28 09:00');
        static::getContainer()->get(\App\Tasks\Projects::class)->sweep();
        self::assertSame(['Vorbei'], array_keys($this->projects('archive')));
        Clock::set('2028-02-29 09:00');
        static::getContainer()->get(\App\Tasks\Projects::class)->sweep();
        self::assertSame([[], ['Messe'], ['Bleibt']], [$this->projects('archive'), array_keys($this->projects()), array_column($this->ok('GET', '/api/tasks')['team'], 'title')]);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM tasks'));
        self::assertInstanceOf(CronRunner::class, static::getContainer()->get(CronRunner::class));
    }
}
