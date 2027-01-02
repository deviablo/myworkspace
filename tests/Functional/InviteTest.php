<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Invitation;
use App\Entity\Member;
use OTPHP\TOTP;
use Symfony\Component\DomCrawler\Crawler;

final class InviteTest extends WorkspaceTestCase
{
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $link = $this->ok('POST', '/api/admin/invitations', ['name' => 'Lukas Meyer', 'login' => 'lukas'])['link'];
        $this->url = (string) parse_url($link, \PHP_URL_PATH);
        $this->client->getCookieJar()->clear();
    }

    /** @param array<string, mixed> $x */
    private function send(array $x = []): Crawler
    {
        $c = $this->client->request('GET', $this->url);
        $this->client->request('POST', $this->url, $x + ['_token' => $c->filter('[name=_token]')->attr('value')]);

        return $this->client->getResponse()->isRedirect($this->url) ? $this->client->followRedirect() : $this->client->getCrawler();
    }

    public function testFiveScreensAndIn(): void
    {
        $c = $this->client->request('GET', $this->url);
        self::assertSame('Hallo Lukas', $c->filter('h1')->text());
        self::assertCount(1, $c->filter('.setic'));
        self::assertStringContainsString('Anna lädt dich', $c->filter('.setlead')->text());
        self::assertStringContainsString('lukas', $this->send()->filter('.setlead')->text());
        self::assertStringContainsString('zu kurz', $this->send(['password' => 'kurz'])->filter('.err')->text());
        $c = $this->send(['password' => 'lukas-passwort-1']);
        $secret = str_replace(' ', '', $c->filter('.setkey code')->text());
        self::assertCount(0, $c->filter('.setic'));
        $uri = (string) $c->filter('.setapp')->attr('href');
        self::assertStringStartsWith('otpauth://', $uri);
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $q);
        self::assertSame('http://localhost/app-symbol/apple-180.png', $q['image'] ?? null);

        $this->em()->clear();
        self::assertSame('!', $this->em()->getRepository(Member::class)->findOneBy(['login' => 'lukas'])?->getPassword());

        self::assertCount(10, $this->send(['code' => TOTP::createFromSecret($secret)->now()])->filter('.codes span'));
        $c = $this->send();
        self::assertSame('Alles bereit', $c->filter('h1')->text());
        self::assertCount(1, $c->filter('[data-notify]'));
        $this->send();
        self::assertResponseRedirects('/');
        self::assertSame('Lukas Meyer', $this->ok('GET', '/api/account')['name'] ?? null);
        self::assertCount(0, $this->em()->getRepository(Invitation::class)->findAll());
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $this->url);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h1', 'gilt nicht mehr');
    }

    /** Set up, but the last button was never pressed: after a reset by the admin it leads nowhere */
    public function testLastButtonEndsWithReset(): void
    {
        $this->send();
        $c = $this->send(['password' => 'lukas-passwort-1']);
        $this->send(['code' => TOTP::createFromSecret(str_replace(' ', '', $c->filter('.setkey code')->text()))->now()]);
        self::assertSame('Alles bereit', $this->send()->filter('h1')->text());
        $m = $this->em()->getRepository(Member::class)->findOneBy(['login' => 'lukas']);
        self::assertNotNull($m);
        static::getContainer()->get(\App\Service\Access::class)->reset($m);
        $this->em()->clear();
        $this->client->request('GET', $this->url);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('POST', $this->url);
        self::assertResponseStatusCodeSame(410);
    }

    public function testInterruptedInvitationContinuesWithTheSameLink(): void
    {
        $this->send();
        $this->send(['password' => 'lukas-passwort-1']);
        $this->client->getCookieJar()->clear();
        self::assertSame('Hallo Lukas', $this->client->request('GET', $this->url)->filter('h1')->text());
        $this->send();
        $c = $this->send(['password' => 'lukas-passwort-2']);
        self::assertSame('Authenticator-App', $c->filter('h1')->text());
        self::assertCount(2, $this->em()->getRepository(Member::class)->findAll());
    }

    public function testEnglishAndForged(): void
    {
        self::assertSame('Hello Lukas', $this->client->request('GET', $this->url, server: ['HTTP_ACCEPT_LANGUAGE' => 'en'])->filter('h1')->text());
        $this->client->request('POST', $this->url, ['password' => 'lukas-passwort-1']);
        self::assertSelectorTextContains('h1', 'Hallo Lukas');
        $this->client->request('GET', '/invite/'.str_repeat('a', 32));
        self::assertResponseStatusCodeSame(410);
    }
}
