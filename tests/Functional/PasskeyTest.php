<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Tests\Support\SoftAuthenticator;

final class PasskeyTest extends WorkspaceTestCase
{
    public function testRegisterAndSignInWithPasskey(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $key = new SoftAuthenticator();

        $this->client->loginUser($anna);
        // Not without the "Is it you?" check, or an unattended computer would be enough to add one's own key
        $this->refused(403, 'POST', '/api/account/passkeys/options');
        $this->refused(403, 'POST', '/api/account/passkeys', ['name' => 'Fremd']);
        $this->confirm();
        $big = $key->create($this->api('POST', '/api/account/passkeys/options'));
        $this->api('POST', '/api/account/passkeys', ['name' => 'Zu groß', 'response' => \is_array($big) ? $big + ['x' => str_repeat('a', 70000)] : $big.str_repeat(' ', 70000)]);
        self::assertNotSame(200, $this->httpStatus());
        self::assertSame([], $this->api('GET', '/api/account/passkeys'));
        $o = $this->api('POST', '/api/account/passkeys/options');
        self::assertSame('localhost', $o['rp']['id']);
        $r = $this->api('POST', '/api/account/passkeys', ['name' => 'Laptop', 'response' => $key->create($o)]);
        self::assertSame(200, $this->httpStatus(), json_encode($r) ?: '');
        self::assertSame('Laptop', $this->api('GET', '/api/account/passkeys')[0]['name']);
        $this->client->request('POST', '/logout');

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $crawler = $this->client->request('GET', '/login/confirm');
        self::assertSelectorExists('[data-passkey-login]');
        $this->client->request('POST', '/logout');
        self::assertResponseRedirects('http://localhost/login', null, '“Cancel” between password and passkey ends the sign-in');
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $crawler = $this->client->request('GET', '/login/confirm');
        $this->client->request('GET', '/login/passkey');
        $req = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotEmpty($req['allowCredentials']);

        $form = $crawler->filter('form[data-passkey-form]')->form();
        $other = new SoftAuthenticator();
        $form->setValues(['code' => (string) json_encode($other->get($req, 'ws-'.$anna->getId()))]);
        $this->client->submit($form);
        $this->client->request('GET', '/api/account', server: ['HTTP_X_WORKSPACE' => '1']);
        self::assertNotSame(200, $this->httpStatus());

        $crawler = $this->client->request('GET', '/login/confirm');
        $this->client->request('GET', '/login/passkey');
        $req = json_decode((string) $this->client->getResponse()->getContent(), true);
        $form = $crawler->filter('form[data-passkey-form]')->form();
        $form->setValues(['code' => (string) json_encode($key->get($req, 'ws-'.$anna->getId()))]);
        $this->client->submit($form);
        $data = $this->api('GET', '/api/account');
        self::assertSame(200, $this->httpStatus());
        self::assertSame('anna', $data['login']);
        self::assertNotNull($this->api('GET', '/api/account/passkeys')[0]['used']);
    }

    public function testLastFactorStays(): void
    {
        $ben = $this->member('ben');
        $key = new SoftAuthenticator();
        $this->client->loginUser($ben);
        $this->confirm();
        $this->api('POST', '/api/account/passkeys', ['name' => 'Handy', 'response' => $key->create($this->api('POST', '/api/account/passkeys/options'))]);
        $id = $this->api('GET', '/api/account/passkeys')[0]['id'];
        static::getContainer()->get(\Doctrine\DBAL\Connection::class)->executeStatement('UPDATE members SET totp_secret = NULL');
        $this->em()->clear();
        $this->api('DELETE', '/api/account/passkeys/'.$id);
        self::assertSame(422, $this->httpStatus());
    }
}
