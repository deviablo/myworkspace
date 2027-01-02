<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class ChangesTest extends WorkspaceTestCase
{
    public function testOnlyTouchedAreasCountUp(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($ben);
        $a = $this->api('GET', '/api/changes');
        self::assertSame($a, $this->api('GET', '/api/changes'), 'Asking changes nothing');

        $this->client->loginUser($anna);
        $this->api('POST', '/api/tasks', ['title' => 'Flyer', 'minutes' => 30, 'team' => true, 'newProject' => 'Allgemein']);
        $this->client->loginUser($ben);
        $b = $this->api('GET', '/api/changes');
        self::assertGreaterThan($a['tasks'], $b['tasks']);
        self::assertSame([$a['calendar'], $a['notes']], [$b['calendar'], $b['notes']]);

        $this->api('POST', '/api/notes', ['title' => 'Idee']);
        $c = $this->api('GET', '/api/changes');
        self::assertGreaterThan($b['notes'], $c['notes']);
        self::assertSame($b['tasks'], $c['tasks']);

        $this->client->getCookieJar()->clear();
        $this->api('GET', '/api/changes');
        self::assertNotSame(200, $this->httpStatus());
    }
}
