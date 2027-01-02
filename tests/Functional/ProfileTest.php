<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use OTPHP\TOTP;

final class ProfileTest extends WorkspaceTestCase
{
    private function jpeg(): string
    {
        return 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'));
    }

    public function testOwnPictureCanBeUploadedSeenByOthersAndRemoved(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($ben);

        $r = $this->api('POST', '/api/account/avatar', ['image' => $this->jpeg()]);
        self::assertSame(200, $this->httpStatus());
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}$/', $r['avatar']);

        $this->client->loginUser($anna);
        $this->client->request('GET', '/api/avatar/'.$ben->getId());
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $members = $this->api('GET', '/api/admin/workspace')['members'];
        self::assertSame($r['avatar'], array_values(array_filter($members, static fn ($m) => 'ben' === $m['login']))[0]['avatar']);

        $this->client->loginUser($ben);
        $this->api('DELETE', '/api/account/avatar');
        $this->client->request('GET', '/api/avatar/'.$ben->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminSetsPictureForSharedMailbox(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $box = $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'displayName' => 'Firma', 'members' => [$ben->getId()], 'imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x']);
        self::assertNull($box['avatar']);

        $this->client->loginUser($ben);
        $this->api('POST', '/api/admin/shared/'.$box['id'].'/avatar', ['image' => $this->jpeg()]);
        self::assertSame(403, $this->httpStatus());

        $this->client->loginUser($anna);
        $v = $this->api('POST', '/api/admin/shared/'.$box['id'].'/avatar', ['image' => $this->jpeg()])['avatar'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}$/', $v);

        $this->client->loginUser($ben);
        $acc = array_values(array_filter($this->api('GET', '/api/mail/accounts'), static fn ($a) => $a['shared']))[0];
        self::assertSame($v, $acc['avatar']);
        $this->client->request('GET', '/api/box-avatar/'.$box['id']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/admin/shared/'.$box['id'].'/avatar');
        $this->client->request('GET', '/api/box-avatar/'.$box['id']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlySmallJpegsAreAccepted(): void
    {
        $this->client->loginUser($this->member('ben'));
        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nxxxx");
        foreach ([$png, 'data:image/jpeg;base64,'.base64_encode('<?php echo 1;'), 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8".str_repeat('a', 500 * 1024))] as $img) {
            $r = $this->api('POST', '/api/account/avatar', ['image' => $img]);
            self::assertSame(422, $this->httpStatus());
            self::assertArrayHasKey('error', $r);
        }
    }

    public function testAvatarsNeedLogin(): void
    {
        $this->client->request('GET', '/api/avatar/1');
        self::assertResponseRedirects('/login');
    }

    /** One signature per private mailbox; the main mailbox's signature also applies in shared ones */
    public function testMainMailboxAndSignatures(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $demo = ['imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x'];
        $url = '/api/admin/members/'.$ben->getId().'/accounts';
        $mine = function () use ($anna, $ben): array {
            $this->client->loginUser($ben);
            $r = array_map(fn (array $a) => [$a['name'], $a['main'], $this->signature($a['id'])], $this->ok('GET', '/api/mail/accounts'));
            $this->client->loginUser($anna);

            return $r;
        };
        $this->client->loginUser($anna);
        $this->ok('PATCH', '/api/admin/members/'.$ben->getId(), ['signature' => 'Nur gemeinsam']);
        $this->ok('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'members' => [$anna->getId(), $ben->getId()]] + $demo);
        self::assertSame([['Info', false, 'Nur gemeinsam']], $mine());

        $a = $this->ok('POST', $url, ['name' => 'Büro', 'address' => 'ben@firma.example', 'signature' => 'Büro-Gruß'] + $demo);
        $b = $this->ok('POST', $url, ['name' => 'Privat', 'address' => 'ben@example.de'] + $demo);
        self::assertSame([true, false, '<p>Büro-Gruß</p>'], [$a['main'], $b['main'], $b['signature']]);
        $this->refused(422, 'PATCH', $url.'/'.$b['id'], ['signature' => str_repeat('a', 4001)], 'zu lang');
        $this->ok('PATCH', $url.'/'.$b['id'], ['signature' => 'Ben privat']);
        self::assertSame([['Büro', true, 'Büro-Gruß'], ['Privat', false, 'Ben privat'], ['Info', false, 'Büro-Gruß']], $mine());

        $this->ok('PATCH', $url.'/'.$a['id'], ['main' => false]);
        self::assertTrue($mine()[0][1]);
        $this->client->loginUser($ben);
        $this->refused(403, 'PATCH', $url.'/'.$b['id'], ['main' => true]);
        $this->client->loginUser($anna);
        $this->ok('PATCH', $url.'/'.$b['id'], ['main' => true]);
        self::assertSame([['Privat', true, 'Ben privat'], ['Büro', false, 'Büro-Gruß'], ['Info', false, 'Ben privat']], $mine());

        $this->ok('DELETE', $url.'/'.$b['id']);
        self::assertSame([['Büro', true, 'Büro-Gruß'], ['Info', false, 'Büro-Gruß']], $mine());
        $this->ok('DELETE', $url.'/'.$a['id']);
        self::assertSame([['Info', false, 'Büro-Gruß']], $mine());
    }

    public function testOnlyTheAdminSetsSignatures(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        foreach ([[$ben, 'ben@firma.example'], [null, 'info@firma.example']] as [$owner, $addr]) {
            $acc = new MailAccount($owner, $owner ? MailAccount::PROTECTED : MailAccount::SHARED, 'Büro', $addr, 'Ben');
            $acc->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
            $this->em()->persist($acc);
            if (null === $owner) {
                $this->em()->persist(new \App\Entity\SharedAccess($acc, $ben));
            }
        }
        $this->em()->flush();

        $this->client->loginUser($ben);
        $this->api('PATCH', '/api/admin/members/'.$ben->getId(), ['signature' => 'Selbst gemacht']);
        self::assertSame(403, $this->httpStatus());

        $this->client->loginUser($anna);
        self::assertSame('<p>Ben Roth</p><p>Firma GmbH</p>', $this->api('PATCH', '/api/admin/members/'.$ben->getId(), ['signature' => "Ben Roth\nFirma GmbH"])['signature']);

        $this->client->loginUser($ben);
        self::assertSame(["Ben Roth\nFirma GmbH", "Ben Roth\nFirma GmbH"], array_map(fn (array $a) => $this->signature($a['id']), $this->api('GET', '/api/mail/accounts')));

        $people = array_column($this->api('GET', '/api/people'), 'addresses', 'name');
        self::assertSame(['ben@firma.example'], $people[$ben->getName()]);
    }

    /** Setting it up again needs the password and a code from the new app; until then the old one stays valid */
    public function testAuthenticatorAppCanBeSetUpAgain(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $was = $anna->getTotpAuthenticationConfiguration()?->getSecret();
        $secret = fn (): ?string => (function () use ($anna) { $this->em()->clear(); return $this->em()->find(Member::class, $anna->getId())?->getTotpAuthenticationConfiguration()?->getSecret(); })();
        $this->refused(422, 'PUT', '/api/account/totp', ['code' => '123456']);
        $this->confirm();
        foreach (['', 'falsch', ['x']] as $bad) {
            $this->refused(422, 'POST', '/api/account/totp', ['password' => $bad]);
        }
        $r = $this->ok('POST', '/api/account/totp', ['password' => 'test-passwort-123']);
        self::assertStringStartsWith('<svg', $r['qr']);
        $new = str_replace(' ', '', $r['secret']);
        self::assertSame($was, $secret());
        $this->refused(422, 'PUT', '/api/account/totp', ['code' => TOTP::createFromSecret((string) $was)->now()]);
        self::assertSame($was, $secret());
        $this->ok('PUT', '/api/account/totp', ['code' => TOTP::createFromSecret($new)->now()]);
        self::assertSame($new, $secret());
        $this->refused(422, 'PUT', '/api/account/totp', ['code' => TOTP::createFromSecret($new)->now()]);
    }

    public function testOthersDevicesAndPasskeysAreOutOfReach(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $s = new \App\Entity\MemberSession('bens-sitzung', $ben, 'Firefox', false);
        $this->em()->persist($s);
        $this->em()->flush();
        $this->client->loginUser($anna);
        self::assertNotContains('Firefox', array_column($this->ok('GET', '/api/account')['sessions'], 'device'));
        $this->api('DELETE', '/api/account/sessions/'.\App\Security\Devices::key($s));
        $this->ok('DELETE', '/api/account/sessions');
        self::assertCount(1, $this->em()->getRepository(\App\Entity\MemberSession::class)->findBy(['member' => $ben]));
    }
}
