<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;

/** Without a cron job the open workspace does its work; System still reports it as missing */
final class HelpTest extends WorkspaceTestCase
{
    public function testOpenWorkspaceHelpsUntilTheCronjobComes(): void
    {
        $this->client->loginUser($this->member('ben'));
        self::assertTrue($this->ok('GET', '/api/changes')['help']);
        self::assertTrue($this->ok('POST', '/api/work')['ran']);
        $this->em()->clear();
        self::assertNull($this->em()->find(WorkspaceSettings::class, 1)?->getLastCronRun(), 'Does not count as a cron job');
        $this->em()->find(WorkspaceSettings::class, 1)?->setLastCronRun(new \DateTimeImmutable());
        $this->em()->flush();
        self::assertFalse($this->ok('GET', '/api/changes')['help']);
        self::assertFalse($this->ok('POST', '/api/work')['ran']);
    }

    public function testDotOnlyForAdmins(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE workspace SET presence_since = ?', ['2020-01-01']);
        $this->em()->clear();
        foreach ([['anna', Member::ROLE_ADMIN, true], ['ben', Member::ROLE_USER, false]] as [$n, $role, $dot]) {
            $this->client->loginUser($this->member($n, $role));
            $boot = json_decode($this->client->request('GET', '/calendar')->filter('#boot')->text(), true);
            self::assertSame($dot, $boot['dot']);
        }
    }
}
