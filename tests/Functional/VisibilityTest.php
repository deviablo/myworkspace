<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;

final class VisibilityTest extends WorkspaceTestCase
{
    private const WEEK = '/api/calendar?from=2027-01-11&to=2027-01-18';
    /** Part of everything nobody else may see */
    private const SECRET = 'GEHEIM';

    private Member $anna;
    private Member $ben;
    private Member $clara;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setToday('2027-01-11 09:00');
        $this->ben = $this->member('ben');
        $this->clara = $this->member('clara', Member::ROLE_ADMIN);
        $this->anna = $this->member('anna');
        $this->client->loginUser($this->anna);
    }

    /** @param array<string, mixed> $x */
    private function add(string $title, int $start, array $x = []): int
    {
        return $this->ok('POST', '/api/events', $x + ['title' => $title, 'day' => '2027-01-12', 'start' => $start, 'minutes' => 60])['id'];
    }

    /** @return list<array<string, mixed>> */
    private function seenBy(Member $m, ?Member $of = null): array
    {
        $this->client->loginUser($m);
        $r = $this->ok('GET', self::WEEK.'&with='.($of ?? $this->anna)->getId())['others'];
        usort($r, static fn ($x, $y) => $x['start'] <=> $y['start']);

        return $r;
    }

    public function testNothingOfOthersWithoutAsking(): void
    {
        $this->add('Kunde '.self::SECRET, 600);
        $this->client->loginUser($this->clara);
        $r = $this->ok('GET', self::WEEK);
        self::assertSame([[], [], []], [$r['events'], $r['others'], $r['slots']]);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($r));
    }

    public function testTitleTimeAndPlaceButNoNoteOrGuests(): void
    {
        $this->add('Kunde', 600, ['location' => 'Büro', 'blocker' => 30, 'note' => self::SECRET, 'guests' => [['email' => self::SECRET.'@example.de', 'name' => self::SECRET]], 'with' => []]);
        $this->add('Arzt '.self::SECRET, 780, ['location' => 'Praxis '.self::SECRET, 'private' => true]);
        foreach ([$this->ben, $this->clara] as $m) {
            $l = $this->seenBy($m);
            $x = ['who' => $this->anna->getId(), 'day' => '2027-01-12'];
            self::assertSame([
                $x + ['start' => 570, 'minutes' => 30, 'title' => null, 'busy' => true],
                $x + ['start' => 600, 'minutes' => 60, 'title' => 'Kunde', 'busy' => false, 'location' => 'Büro'],
                $x + ['start' => 660, 'minutes' => 30, 'title' => null, 'busy' => true],
                $x + ['start' => 780, 'minutes' => 60, 'title' => null, 'busy' => true],
            ], $l);
        }
    }

    public function testShowDetailsOffHidesEverything(): void
    {
        $this->add('Kunde '.self::SECRET, 600, ['location' => self::SECRET, 'with' => [$this->clara->getId()]]);
        $this->ok('PUT', '/api/settings/calendar', ['showDetails' => false]);
        self::assertSame([[null, true]], array_map(static fn ($x) => [$x['title'], $x['busy']], $this->seenBy($this->ben)));
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($this->seenBy($this->ben, $this->clara)));
        self::assertCount(1, $this->seenBy($this->ben, $this->clara));
        self::assertSame('Kunde '.self::SECRET, $this->seenBy($this->clara)[0]['title']);
    }

    public function testPrivateStaysHiddenInTheCalendarOfTheInvited(): void
    {
        $id = $this->add('Gehalt '.self::SECRET, 600, ['private' => true, 'with' => [$this->clara->getId()]]);
        self::assertSame([null], array_column($this->seenBy($this->ben, $this->clara), 'title'));
        self::assertStringNotContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());
        $this->client->loginUser($this->clara);
        $this->ok('POST', "/api/events/$id/decline");
        self::assertSame([], $this->seenBy($this->ben, $this->clara));
        self::assertCount(1, $this->seenBy($this->ben));
    }

    public function testSearchFindsOnlyOwnAndInvited(): void
    {
        $id = $this->add('Projekt Alpha', 600, ['location' => 'Halle', 'with' => [$this->clara->getId()]]);
        $this->add('Projekt Privat', 780, ['private' => true]);
        self::assertSame(['Projekt Alpha', 'Projekt Privat'], array_column($this->ok('GET', '/api/search/events?q=projekt'), 'title'));
        self::assertSame(['Projekt Alpha'], array_column($this->ok('GET', '/api/search/events?q=halle'), 'title'));
        $this->client->loginUser($this->ben);
        self::assertSame([], $this->ok('GET', '/api/search/events?q=projekt'));
        $this->client->loginUser($this->clara);
        $r = $this->ok('GET', '/api/search/events?q=projekt');
        self::assertSame([['Projekt Alpha', '2027-01-12', 600]], array_map(static fn ($e) => [$e['title'], $e['day'], $e['start']], $r));
        $this->ok('POST', "/api/events/$id/decline");
        self::assertSame([], $this->ok('GET', '/api/search/events?q=projekt'));
    }

    public function testSubscriptionsShowOnlyThatTimeIsTaken(): void
    {
        $em = $this->em();
        $anna = $em->find(Member::class, $this->anna->getId());
        $day = new \DateTimeImmutable('2027-01-12');
        foreach ([[true, true, 600], [true, false, 720], [false, true, 840]] as $i => [$blocking, $shown, $start]) {
            $s = new Subscription($anna, 'https://example.org/'.$i.self::SECRET, self::SECRET, '#7a6ff0');
            $s->setBlocking($blocking);
            $s->setShown($shown);
            $em->persist($s);
            $em->persist(new SubscriptionEvent($s, self::SECRET, self::SECRET, $day->setTime(0, $start), $day->setTime(0, $start + 60), false));
            $em->persist(new SubscriptionEvent($s, self::SECRET, '', $day, $day, true));
        }
        $em->flush();
        self::assertSame([['who' => $this->anna->getId(), 'day' => '2027-01-12', 'start' => 600, 'minutes' => 60, 'title' => null, 'busy' => true]], $this->seenBy($this->ben));
        self::assertStringNotContainsString(self::SECRET, (string) $this->client->getResponse()->getContent());
        $this->client->loginUser($this->anna);
        $r = $this->ok('GET', self::WEEK);
        self::assertSame([600, 840], array_column($r['feed'], 'start'));
        self::assertCount(2, $r['feedDays']['2027-01-12']);
    }

    public function testAtMostThreeCalendarsAndNeverMyOwn(): void
    {
        $ids = [];
        foreach (['dora', 'emil', 'frida', 'gustav'] as $name) {
            $m = $this->member($name);
            $ids[] = $m->getId();
            $this->client->loginUser($m);
            $this->add('Termin '.$name, 600);
        }
        $this->client->loginUser($this->anna);
        $this->add('Meiner', 600);
        $r = $this->ok('GET', self::WEEK.'&with='.implode(',', $ids))['others'];
        self::assertSame(\array_slice($ids, 0, 3), array_column($r, 'who'));
        self::assertSame([], $this->ok('GET', self::WEEK.'&with='.$this->anna->getId().',999,x')['others']);
    }
}
