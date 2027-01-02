<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use OTPHP\TOTP;

final class AccessTest extends WorkspaceTestCase
{
    public function testEveryResponseIsHiddenFromSearchEngines(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        self::assertStringContainsString("frame-ancestors 'none'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testPagesNeedLogin(): void
    {
        $this->client->request('GET', '/settings/account');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/api/account');
        self::assertResponseRedirects('/login');
    }

    public function testInstallIsLockedAfterInstallation(): void
    {
        $this->client->request('GET', '/install');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Schon eingerichtet');
    }

    public function testLoginNeedsPasswordAndSecondFactor(): void
    {
        $this->member('anna', Member::ROLE_ADMIN);
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'falsch-falsch-1']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.err', 'Benutzername oder Passwort stimmt nicht.');

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $this->client->followRedirects();
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('h2', 'Bestätigen');

        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => '000000']));
        self::assertSelectorTextContains('.err', 'Der Code stimmt nicht.');

        $code = TOTP::createFromSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')->now();
        $crawler = $this->client->request('GET', '/login/confirm');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => $code]));
        self::assertSelectorExists('#app');
        $data = $this->api('GET', '/api/account');
        self::assertSame('anna', $data['login']);
        self::assertSame('login', $this->em()->getRepository(\App\Entity\AuditEntry::class)->findOneBy([], ['id' => 'DESC'])?->getEvent());
        self::assertCount(1, $data['sessions']);
    }

    public function testAtMostFiveDevices(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $em = $this->em();
        // Five other devices, plus an expired one that no longer counts
        foreach (range(1, 6) as $i) {
            $s = new \App\Entity\MemberSession(str_repeat((string) $i, 26), $anna, 'Mozilla/5.0 (Gerät '.$i.')', false);
            if (6 === $i) {
                (new \ReflectionProperty(\App\Entity\MemberSession::class, 'lastSeen'))->setValue($s, new \DateTimeImmutable('-9 hours'));
            }
            $em->persist($s);
        }
        $em->flush();

        $this->client->loginUser($anna);
        $this->client->request('GET', '/calendar');
        self::assertResponseRedirects('/login/devices');
        $this->api('GET', '/api/account');
        self::assertSame(409, $this->httpStatus());
        $page = $this->client->request('GET', '/login/devices');
        self::assertSelectorTextContains('h2', 'Zu viele Geräte');
        self::assertCount(5, $page->filter('.devrow'));

        $this->client->submit($page->filter('.devrow button')->first()->form());
        self::assertResponseRedirects('/');
        $data = $this->api('GET', '/api/account');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(5, $data['sessions']);
        self::assertSame(1, \count(array_filter($data['sessions'], static fn ($x) => $x['current'])));
    }

    public function testApiRejectsChangesWithoutOwnHeader(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben'], header: false);
        self::assertSame(403, $this->httpStatus());
    }

    public function testUsersCannotUseAdministration(): void
    {
        $this->client->loginUser($this->member('ben'));
        $this->api('GET', '/api/admin/workspace');
        self::assertSame(403, $this->httpStatus());
    }

    public function testCronNeedsSecret(): void
    {
        $this->client->request('GET', '/cron/'.str_repeat('0', 32));
        self::assertResponseStatusCodeSame(404);
        $secret = static::getContainer()->get(\App\Install\InstallState::class)->cronSecret();
        $this->client->request('GET', '/cron/'.$secret);
        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['ran']);
    }

    public function testSecondFactorIsLockedAfterFiveWrongCodes(): void
    {
        $this->member('anna', Member::ROLE_ADMIN);
        $login = function (): void {
            $crawler = $this->client->request('GET', '/login');
            $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        };
        $login();
        for ($i = 0; $i < 5; ++$i) {
            $crawler = $this->client->request('GET', '/login/confirm');
            $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => '000000']));
        }
        self::assertResponseRedirects('/login?locked=1');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.err', 'Zu viele falsche Codes');

        $login();
        $crawler = $this->client->request('GET', '/login/confirm');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => $this->code()]));
        self::assertResponseRedirects('/login?locked=1');
    }

    public function testWrongPasswordsAreSlowedDown(): void
    {
        $this->member('anna');
        for ($i = 0; $i < 6; ++$i) {
            $this->password('falsch-falsch-'.$i);
        }
        $this->password();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.err', 'Zu viele Fehlversuche');
    }

    public function testCorrectCodeDoesNotHelpWhileLocked(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $tries = static::getContainer()->get(\App\Security\CodeTries::class);
        for ($i = 0; $i < 5; ++$i) {
            self::assertTrue($tries->take($anna));
        }
        self::assertFalse($tries->take($anna));
        $crawler = $this->client->request('GET', '/login/confirm');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => TOTP::createFromSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')->now()]));
        self::assertResponseRedirects('/login?locked=1');
        $this->client->request('GET', '/api/account', server: ['HTTP_X_WORKSPACE' => '1']);
        self::assertNotSame(200, $this->httpStatus());
    }

    private function password(string $pw = 'test-passwort-123'): void
    {
        $page = $this->client->request('GET', '/login');
        $this->client->submit($page->selectButton('Weiter')->form(['login' => 'anna', 'password' => $pw]));
    }

    public function testEveryCodeWorksOnce(): void
    {
        $this->client->loginUser($this->member('anna'));
        $code = $this->code();
        $this->ok('POST', '/api/account/confirm', ['code' => $code]);
        $this->refused(422, 'POST', '/api/account/confirm', ['code' => $code], 'Code');
    }

    /** Putting the code in the URL as well does not bypass the rate limit */
    public function testTriesCountWhereverTheCodeIs(): void
    {
        $this->member('anna');
        $this->password();
        $db = static::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $page = $this->client->request('GET', '/login/confirm');
        $form = $page->selectButton('Bestätigen')->form(['code' => '{']);
        $this->client->request('POST', $form->getUri().'?code=123456', $form->getPhpValues());
        self::assertSame(1, (int) $db->fetchOne('SELECT code_tries FROM members'));
    }

    public function testCodeWithSpaceIsFine(): void
    {
        $this->member('anna');
        $this->password();
        $page = $this->client->request('GET', '/login/confirm');
        $this->client->submit($page->selectButton('Bestätigen')->form(['code' => trim(chunk_split($this->code(), 3, ' '))]));
        self::assertSame('anna', $this->ok('GET', '/api/account')['login']);
    }

    /** Knowing only the password locks nobody out for good: a backup code always works */
    public function testBackupCodeWorksWhileLocked(): void
    {
        $anna = $this->member('anna');
        $anna->setBackupCodes(['AB2C-3D4E']);
        $this->em()->flush();
        $tries = static::getContainer()->get(\App\Security\CodeTries::class);
        while ($tries->take($anna)) {}
        $this->password();
        $page = $this->client->request('GET', '/login/confirm');
        $this->client->submit($page->selectButton('Bestätigen')->form(['code' => 'ab2c-3d4e']));
        self::assertSame('anna', $this->ok('GET', '/api/account')['login']);
        $this->client->request('GET', '/calendar');
        self::assertStringContainsString('"tried":true', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/calendar');
        self::assertStringContainsString('"tried":false', (string) $this->client->getResponse()->getContent());
    }

    /** Each further round of wrong codes locks for longer; a day of quiet or one correct code resets it */
    public function testLockGrows(): void
    {
        $anna = $this->member('anna');
        $tries = static::getContainer()->get(\App\Security\CodeTries::class);
        $db = static::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $pauses = [];
        for ($round = 0; $round < 6; ++$round) {
            while ($tries->take($anna)) {}
            $pauses[] = (int) round(((int) $db->fetchOne('SELECT code_until FROM members') - time()) / 60);
            $db->executeStatement('UPDATE members SET code_until = ?', [time() - 1]);
        }
        self::assertSame([15, 30, 60, 120, 240, 240], $pauses);
        $db->executeStatement('UPDATE members SET code_until = ?', [time() - 90000]);
        $tries->take($anna);
        self::assertLessThan(16 * 60, (int) $db->fetchOne('SELECT code_until FROM members') - time());
    }

    /** Password entered, code still pending: if the password changes meanwhile, this half sign-in is void */
    public function testHalfLoginEndsWithNewPassword(): void
    {
        $this->member('anna');
        $this->password();
        $this->client->request('GET', '/login/confirm');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/login/devices');
        self::assertResponseRedirects();
        self::assertStringEndsWith('/login/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        static::getContainer()->get(\Doctrine\DBAL\Connection::class)->executeStatement("UPDATE members SET password = CONCAT(password, 'x')");
        $this->em()->clear();
        $this->client->request('GET', '/login/confirm');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/login/confirm');
        self::assertResponseRedirects();
    }

    public function testNewPasswordSignsOutOthers(): void
    {
        $anna = $this->member('anna');
        $em = $this->em();
        $em->persist(new \App\Entity\MemberSession(str_repeat('b', 26), $anna, 'Fremd', true));
        $em->flush();
        $db = static::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $db->insert('rememberme_token', ['series' => 'fremd', 'value' => 'x', 'lastUsed' => '2027-01-01 00:00:00', 'class' => '', 'username' => 'anna']);
        $this->client->loginUser($anna);
        $this->refused(422, 'POST', '/api/account/password', ['current' => 'falsch', 'new' => 'ein-neues-passwort']);
        $this->ok('POST', '/api/account/password', ['current' => 'test-passwort-123', 'new' => 'ein-neues-passwort']);
        self::assertSame(['0', '0'], array_map(strval(...), [$db->fetchOne('SELECT COUNT(*) FROM rememberme_token'), $db->fetchOne("SELECT COUNT(*) FROM member_sessions WHERE agent = 'Fremd'")]));
    }

    public function testPasswordTriesAreLimited(): void
    {
        $this->client->loginUser($this->member('anna'));
        $this->confirm();
        for ($i = 0; $i < 5; ++$i) {
            $this->refused(422, 'POST', '/api/account/totp', ['password' => 'falsch'], 'stimmt nicht');
        }
        $this->refused(422, 'POST', '/api/account/totp', ['password' => 'test-passwort-123'], '15 Minuten');
    }

    public function testLastingAccessNeedsConfirmation(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $id = $this->ok('POST', '/api/admin/invitations', ['name' => 'Clara'])['id'];
        $this->refused(403, 'POST', '/api/account/totp', ['password' => 'test-passwort-123'], 'bestätige');
        $calls = [['POST', '/api/account/backup-codes', []], ['POST', '/api/admin/invitations', ['name' => 'Dora', 'role' => 'admin']], ['PATCH', '/api/admin/invitations/'.$id, ['role' => 'admin']],
            ['PATCH', '/api/admin/members/'.$ben->getId(), ['role' => 'admin']], ['POST', '/api/admin/members/'.$ben->getId().'/reset', []]];
        foreach ($calls as [$m, $u, $b]) {
            $this->refused(403, $m, $u, $b, 'bestätige');
        }
        $this->confirm();
        foreach ($calls as [$m, $u, $b]) {
            $this->ok($m, $u, $b);
        }
    }

    public function testOnlyUsableAdminsCount(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben', Member::ROLE_ADMIN);
        $ben->setPassword('!');
        $this->em()->flush();
        $this->client->loginUser($anna);
        $this->confirm();
        $this->refused(422, 'PATCH', '/api/admin/members/'.$anna->getId(), ['role' => 'user'], 'einzige Admin');
        $this->refused(422, 'POST', '/api/admin/members/'.$anna->getId().'/reset', null, 'einzige Admin');
    }

    public function testLinksInMailsIgnoreForeignHosts(): void
    {
        $address = static::getContainer()->get(\App\Service\Address::class);
        $evil = \Symfony\Component\HttpFoundation\Request::create('https://evil.example/book/x');
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->client->request('GET', '/calendar');
        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost', $address->url($evil));
    }

    public function testBackgroundRequestsAreNotTheTargetAfterLogin(): void
    {
        $target = fn () => $this->client->getRequest()->getSession()->get('_security.main.target_path');
        $this->client->request('GET', '/api/changes');
        self::assertNull($target());
        $this->client->request('GET', '/tasks');
        self::assertStringEndsWith('/tasks', (string) $target());
        $this->client->request('GET', '/api/tasks');
        self::assertStringEndsWith('/tasks', (string) $target(), 'The last real page stays the target');
    }

    /** Covers every existing API route */
    public function testNoApiAddressWithoutLogin(): void
    {
        $n = 0;
        foreach (static::getContainer()->get('router')->getRouteCollection() as $route) {
            if (str_starts_with($route->getPath(), '/api/')) {
                $fill = [];
                foreach ($route->compile()->getPathVariables() as $v) {
                    $rule = $route->getRequirement($v) ?? '.+';
                    $fill['{'.$v.'}'] = array_values(array_filter(['1', str_repeat('a', 16), str_repeat('a', 24).'.png', str_repeat('a', 32), explode('|', $rule)[0]], static fn (string $x) => 1 === preg_match('#^(?:'.$rule.')$#', $x)))[0] ?? self::fail('No example for '.$route->getPath());
                }
                foreach ($route->getMethods() ?: ['GET'] as $m) {
                    ++$n;
                    $this->api($m, strtr($route->getPath(), $fill), 'GET' === $m ? null : []);
                    self::assertSame(302, $this->httpStatus(), $m.' '.$route->getPath());
                }
            }
        }
        self::assertGreaterThan(100, $n);
    }
}
