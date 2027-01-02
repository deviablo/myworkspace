<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\PresenceHistory;
use App\Entity\Member;
use App\Entity\WorkspaceSettings;

final class ModeTest extends WorkspaceTestCase
{
    private function single(): Member
    {
        $me = $this->member('alex', Member::ROLE_ADMIN);
        $this->client->loginUser($me);

        return $me;
    }

    public function testSingleHasNoTeamFunctions(): void
    {
        $this->single();
        $w = $this->api('GET', '/api/admin/workspace');
        self::assertTrue($w['single']);

        $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@beispiel.example', 'password' => 'x']);
        self::assertSame(409, $this->httpStatus());
        $note = $this->api('POST', '/api/notes', ['title' => 'Idee']);
        $this->api('PUT', '/api/notes/'.$note['id'].'/share', ['all' => true]);
        self::assertSame(409, $this->httpStatus());

        $c = $this->api('POST', '/api/contacts', ['address' => 'lena@beispiel.example', 'name' => 'Lena']);
        self::assertNull($c['box']);

        $this->client->request('GET', '/calendar');
        self::assertStringContainsString('"single":true', (string) $this->client->getResponse()->getContent());
    }

    public function testInvitationMakesTeamAtOnce(): void
    {
        $this->single();
        $r = $this->api('POST', '/api/admin/invitations', ['name' => 'Ben']);
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('/invite/', $r['link']);
        $w = $this->api('GET', '/api/admin/workspace');
        self::assertFalse($w['single']);
        self::assertTrue($w['lastOther']);
        self::assertNull($w['shrinkInvitation']);
        $this->client->request('GET', '/calendar');
        self::assertStringContainsString('"single":false', (string) $this->client->getResponse()->getContent());

        $this->api('DELETE', '/api/admin/invitations/'.$w['invitations'][0]['id']);
        self::assertSame(200, $this->httpStatus());
        self::assertTrue($this->api('GET', '/api/admin/workspace')['single']);
    }

    private function box(Member $m): int
    {
        $a = new \App\Entity\MailAccount(null, \App\Entity\MailAccount::SHARED, 'Info', 'info@firma.example', 'Firma');
        $this->em()->persist($a);
        $this->em()->persist(new \App\Entity\SharedAccess($a, $this->em()->find(Member::class, $m->getId()) ?? throw new \LogicException()));
        $this->em()->flush();

        return (int) $a->getId();
    }

    public function testShrinkingHidesForeignAddressBooks(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($ben);
        $this->api('POST', '/api/contacts', ['address' => 'lena@beispiel.example', 'name' => 'Lena', 'account' => $this->box($ben)]);
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($anna);
        self::assertSame([], (array) $this->api('GET', '/api/admin/workspace')['shrinkMembers']);
        $this->ok('DELETE', '/api/admin/members/'.$ben->getId().'?shared=keep');
        self::assertStringNotContainsString('lena@', (string) json_encode($this->ok('GET', '/api/contacts/all')));
    }

    public function testShrinkingToOneAsksAndHandsOverSharedThings(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($ben);
        $n = $this->api('POST', '/api/notes', ['title' => 'Bens Liste']);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);
        $box = $this->box($ben);
        $this->em()->persist(new \App\Entity\SharedAccess($this->em()->find(\App\Entity\MailAccount::class, $box) ?? throw new \LogicException(), $this->em()->find(Member::class, $anna->getId()) ?? throw new \LogicException()));
        $this->em()->flush();
        $c = $this->api('POST', '/api/contacts', ['address' => 'lena@beispiel.example', 'name' => 'Lena', 'account' => $box]);
        self::assertSame($box, $c['box']);

        // Separate session for Anna: Ben's sessions end when he is removed
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($anna);
        $w = $this->api('GET', '/api/admin/workspace');
        self::assertSame(['notes' => 1, 'contacts' => 1], $w['shrinkMembers'][(string) $ben->getId()]);
        $r = $this->api('DELETE', '/api/admin/members/'.$ben->getId());
        self::assertSame(409, $this->httpStatus());
        self::assertSame(['notes' => 1, 'contacts' => 1], $r['shrink']);

        $this->api('DELETE', '/api/admin/members/'.$ben->getId().'?shared=keep');
        self::assertSame(200, $this->httpStatus());
        $notes = $this->api('GET', '/api/notes');
        self::assertContains('Bens Liste', array_column($notes['notes'] ?? $notes, 'title'));
        $contacts = $this->api('GET', '/api/contacts');
        $lena = array_values(array_filter($contacts['contacts'] ?? $contacts, static fn ($x) => 'lena@beispiel.example' === $x['address']));
        self::assertCount(1, $lena);
        self::assertNull($lena[0]['box']);
        self::assertTrue($this->api('GET', '/api/admin/workspace')['single']);
    }

    public function testShrinkingToOneCanDeleteSharedThings(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben']);
        $this->api('POST', '/api/contacts', ['address' => 'lena@beispiel.example', 'name' => 'Lena', 'account' => $this->box($anna)]);
        $w = $this->api('GET', '/api/admin/workspace');
        self::assertSame(['notes' => 0, 'contacts' => 1], $w['shrinkInvitation']);
        $this->api('DELETE', '/api/admin/invitations/'.$w['invitations'][0]['id'].'?shared=delete');
        self::assertSame(200, $this->httpStatus());
        $contacts = $this->api('GET', '/api/contacts');
        self::assertSame([], array_values(array_filter($contacts['contacts'] ?? $contacts, static fn ($x) => 'lena@beispiel.example' === ($x['address'] ?? ''))));
    }

    public function testTeamStaysWithMoreThanTwo(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->member('clara');
        $this->client->loginUser($anna);
        self::assertFalse($this->api('GET', '/api/admin/workspace')['lastOther']);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId());
        self::assertSame(200, $this->httpStatus());
        self::assertFalse($this->api('GET', '/api/admin/workspace')['single']);
    }

    public function testCronFixesPastDaysOnce(): void
    {
        $me = $this->single();
        $em = $this->em();
        $ws = $em->find(WorkspaceSettings::class, 1);
        $start = new \DateTimeImmutable('monday -1 week');
        (new \ReflectionProperty(WorkspaceSettings::class, 'presenceSince'))->setValue($ws, $start);
        $ws->setPresenceFixed($start->modify('-1 day'));
        (new \ReflectionProperty(Member::class, 'createdAt'))->setValue($me, $start->modify('-30 days'));
        $em->flush();
        /** @var PresenceHistory $h */
        $h = static::getContainer()->get(PresenceHistory::class);
        $n = $h->fixPast($start->modify('+7 days'));
        $workdays = \count(array_filter(array_map(static fn ($i) => $start->modify("+$i days"), range(0, 4)), static fn ($d) => !\App\Calendar\Holidays::isHoliday($d, '')));
        self::assertSame($workdays, $n, 'Monday to Friday without holidays');
        self::assertSame(0, $h->fixPast($start->modify('+7 days')));
    }
}
