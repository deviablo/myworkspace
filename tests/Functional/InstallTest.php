<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Install\Setup;
use App\System\Files;
use OTPHP\TOTP;
use Symfony\Component\DomCrawler\Crawler;

final class InstallTest extends WorkspaceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clean();
        @unlink($this->state()->lockFile());
    }

    protected function tearDown(): void
    {
        $this->clean();
        Files::put($this->state()->lockFile(), 'test');
        parent::tearDown();
    }

    private function state(): InstallState { return static::getContainer()->get(InstallState::class); }
    private function setup_(): Setup { return static::getContainer()->get(Setup::class); }

    private function clean(): void
    {
        foreach (['setup.json', 'setup.lock', 'work', 'probe.txt', '.env.local'] as $f) {
            Files::remove($this->state()->paths->data.'/'.$f);
        }
    }

    /** @param array<string, mixed> $x */
    private function send(array $x = []): Crawler
    {
        $c = $this->client->request('GET', '/install');
        $this->client->request('POST', '/install', $x + ['_token' => $c->filter('[name=_token]')->attr('value')]);

        return $this->client->getResponse()->isRedirect('/install') ? $this->client->followRedirect() : $this->client->getCrawler();
    }

    private function enter(string $step = 'check', string $mode = 'new'): void
    {
        $this->send('restore' === $mode ? ['restore' => 1] : []);
        $this->setup_()->write(['step' => $step]);
    }

    public function testEverythingLeadsToTheAssistant(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseRedirects('/install');
        $this->client->request('GET', '/install');
        self::assertSelectorTextContains('h1', 'Willkommen');
        $this->client->request('GET', '/install', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertSelectorTextContains('h1', 'Welcome');
        // Authenticator apps fetch the icon during setup already
        $this->client->request('GET', '/app-symbol/apple-180.png');
        self::assertResponseIsSuccessful();
    }

    public function testOnlyTheBrowserThatStartedGoesOn(): void
    {
        self::assertSame('Dein Webspace passt', $this->send()->filter('h1')->text());
        $this->setup_()->write(['step' => 'me']);
        $mine = $this->client->getCookieJar()->get(Setup::COOKIE);
        self::assertNotNull($mine);
        self::assertTrue($mine->isHttpOnly());
        self::assertStringNotContainsString($mine->getValue(), (string) file_get_contents($this->state()->paths->data.'/setup.json'), 'Only the hash is stored');
        foreach ([null, 'geraten'] as $guess) {
            $this->client->getCookieJar()->clear();
            null === $guess || $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie(Setup::COOKIE, $guess));
            $c = $this->client->request('GET', '/install');
            self::assertResponseStatusCodeSame(403);
            self::assertSame('Schon begonnen', $c->filter('h1')->text());
            self::assertCount(0, $c->filter('form'));
            $this->client->request('POST', '/install', ['name' => 'Eve', 'login' => 'eve', 'password' => 'fremdes-passwort-1']);
            self::assertResponseStatusCodeSame(403);
            foreach ([['PUT', '/install/upload/'.str_repeat('a', 32).'?at=0'], ['POST', '/install/restore'], ['GET', '/install/cron-status'], ['GET', '/install/level-status']] as [$m, $u]) {
                $this->client->request($m, $u);
                self::assertResponseStatusCodeSame(404);
            }
        }
        self::assertCount(0, $this->em()->getRepository(Member::class)->findAll());
        $this->client->getCookieJar()->set($mine);
        self::assertSame('Dein Zugang', $this->client->request('GET', '/install')->filter('h1')->text());
    }

    public function testStartsOnlyShortlyAfterTheUpload(): void
    {
        $dir = sys_get_temp_dir().'/ws-late-'.bin2hex(random_bytes(4));
        mkdir($dir.'/versions/1.0.0', 0755, true);
        Files::put($dir.'/current', "1.0.0\n");
        $c = static::getContainer();
        $s = new Setup(new InstallState($dir.'/versions/1.0.0', 'prod'), $c->get(\App\Service\Backup::class), $this->em()->getConnection(), $this->em(), $c->get(\App\Install\SchemaUpdater::class), 'prod');
        self::assertFalse($s->late(time() + 7100));
        self::assertTrue($s->late(time() + 7300));
        $r = \Symfony\Component\HttpFoundation\Request::create('https://workspace.example/install');
        self::assertTrue($s->claim($r, 'new')?->isSecure());
        self::assertNull($s->claim($r, 'new'), 'The second one is too late');
        Files::remove($dir);
    }

    /** Nothing secret is created before the domain points to "public" */
    public function testWithoutAWorkingLockTheDomainComesFirst(): void
    {
        $this->enter('db');
        $this->setup_()->write(['must' => true]);
        $c = $this->client->request('GET', '/install');
        self::assertSame('Ein Schritt noch', $c->filter('h1')->text());
        self::assertCount(0, $c->filter('[value=normal]'), 'Normal security is not available here');
        self::assertStringContainsString('zeigt noch auf den bisherigen Ordner', $this->send(['level' => 'normal', 'host' => 'x'])->filter('.err')->text());
        self::assertFileDoesNotExist($this->state()->envFile());
    }

    public function testStopsWhenDataIsReadableFromOutside(): void
    {
        $this->enter();
        $c = $this->client->request('GET', '/install');
        $urls = $c->filter('[data-url]')->extract(['data-url']);
        self::assertGreaterThan(2, \count($urls));
        $token = $this->setup_()->probes()['token'];
        $good = array_fill_keys($urls, '404 ');
        self::assertStringContainsString('nicht fertig', $this->send(['probe' => []])->filter('.err')->text(), 'It does not go on without a result');
        self::assertStringContainsString('aus dem Netz lesbar', $this->send(['probe' => [$urls[0] => $token] + $good])->filter('.err')->text());
        self::assertSame('Datenbank', $this->send(['probe' => $good])->filter('h1')->text());
        self::assertFileDoesNotExist($this->state()->paths->data.'/probe.txt');
    }

    public function testDatabaseIsCheckedAtOnce(): void
    {
        $this->enter('db');
        $p = $this->em()->getConnection()->getParams();
        $at = ['host' => $p['host'].':'.$p['port'], 'name' => $p['dbname'], 'user' => $p['user'], 'pass' => $p['password']];
        foreach ([
            [['pass' => 'falsch'], 'Stimmen Benutzername und Passwort?'],
            [['name' => 'gibt_es_nicht'], 'gibt es nicht'],
            [['host' => '127.0.0.1:3399'], 'antwortet nicht'],
            [['host' => 'x;dbname=y'], 'Diesen Server gibt es nicht'],
            [['host' => ''], 'füll Server'],
            [[], 'schon ein Workspace'],
        ] as [$x, $say]) {
            $c = $this->send($x + $at);
            self::assertStringContainsString($say, $c->filter('.err')->text());
        }
        self::assertSame($at['name'], $c->filter('[name=name]')->attr('value'), 'What was typed stays');
        self::assertSame('', (string) $c->filter('[name=pass]')->attr('value'));
        self::assertFileDoesNotExist($this->state()->envFile());
    }

    public function testFromAccessToOpenWorkspace(): void
    {
        $this->enter('me');
        $c = $this->send(['name' => 'Anna Berg', 'login' => 'anna', 'password' => 'kurz']);
        self::assertStringContainsString('zu kurz', $c->filter('.err')->text());
        self::assertSame('Anna Berg', $c->filter('[name=name]')->attr('value'));
        self::assertSame('Authenticator-App', $this->send(['name' => 'Anna Berg', 'login' => 'anna', 'password' => 'ein-langes-passwort'])->filter('h1')->text());
        self::assertSame('Dein Zugang', $this->send(['back' => 1])->filter('h1')->text());
        $c = $this->send(['name' => 'Anna Berg', 'login' => 'anna.b', 'password' => 'ein-langes-passwort']);
        self::assertStringContainsString('stimmt nicht', $this->send(['code' => '000000'])->filter('.err')->text());
        $secret = str_replace(' ', '', $c->filter('.setkey code')->text());
        $c = $this->send(['code' => TOTP::createFromSecret($secret)->now()]);
        self::assertCount(10, $c->filter('.codes span'));

        $mine = $this->client->getCookieJar()->get(Setup::COOKIE);
        $this->client->getCookieJar()->clear();
        self::assertNotNull($mine);
        $this->client->getCookieJar()->set($mine);
        $c = $this->client->request('GET', '/install');
        self::assertSame('Notfallcodes', $c->filter('h1')->text());

        $c = $this->send();
        self::assertSame('Dein Workspace', $c->filter('h1')->text());
        self::assertSame(\App\Service\Theme::css('#2f6fdb'), $c->filter('[value="#2f6fdb"]')->attr('data-css'));
        $c = $this->send(['accent' => '#0f766e', 'state' => 'Bayern']);
        self::assertStringContainsString(\App\Service\Theme::css('#0f766e'), $c->filter('#ws-theme')->html(), 'The colour already applies to the next steps');
        self::assertStringContainsString('/cron/'.$this->state()->cronSecret(), (string) $c->filter('input[readonly]')->attr('value'));
        $this->client->request('GET', '/install/cron-status');
        self::assertSame('{"ok":false}', $this->client->getResponse()->getContent());
        self::assertSame('Alles bereit', $this->send()->filter('h1')->text(), '“Later” works too');
        $this->send();
        self::assertResponseRedirects('/');
        $this->em()->clear();
        $m = $this->em()->getRepository(Member::class)->findAll();
        self::assertCount(1, $m);
        self::assertSame(['anna.b', Member::ROLE_ADMIN], [$m[0]->getLogin(), $m[0]->getRole()]);
        self::assertSame('Bayern', $this->em()->find(WorkspaceSettings::class, 1)?->getHolidayState());

        self::assertSame('Anna Berg', $this->ok('GET', '/api/account')['name'] ?? null);
        self::assertNull($this->client->getCookieJar()->get(Setup::COOKIE));
        self::assertFileDoesNotExist($this->state()->paths->data.'/setup.json');
        $this->client->request('GET', '/install');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheWayBackLeadsToTheBeginning(): void
    {
        $this->enter('db', 'restore');
        $this->setup_()->write(['form' => ['host' => 'db.example', 'name' => 'ws', 'user' => 'me']]);
        self::assertSame('db.example', $this->client->request('GET', '/install')->filter('[name=host]')->attr('value'), 'What worked before stays');
        $this->send(['back' => 1]);
        self::assertSame('Willkommen', $this->send(['back' => 1])->filter('h1')->text());
        self::assertSame('Dein Webspace passt', $this->send()->filter('h1')->text());
        self::assertSame('new', $this->setup_()->read()['mode'], 'Now a new workspace instead of restoring');
    }

    public function testRestorePathHasItsOwnSteps(): void
    {
        $this->enter('file', 'restore');
        $c = $this->client->request('GET', '/install');
        self::assertSame('Deine Sicherung', $c->filter('h1')->text());
        $head = ['HTTP_X_SETUP' => $c->filter('[name=_token]')->attr('value')];
        $id = str_repeat('a', 32);
        $this->client->request('PUT', '/install/upload/'.$id.'?at=0', content: 'keine sicherung');
        self::assertResponseStatusCodeSame(404, 'Nur mit Kennzeichen dieser Seite');
        $this->client->request('PUT', '/install/upload/'.$id.'?at=0', server: $head, content: 'keine sicherung');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/install/restore', server: $head, content: (string) json_encode(['upload' => $id, 'password' => 'egal']));
        self::assertResponseStatusCodeSame(422);
        // Finished, but the response got lost: the browser asks again
        $this->setup_()->write(['step' => 'auto']);
        $this->client->request('POST', '/install/restore', server: $head, content: '{}');
        self::assertSame(true, json_decode((string) $this->client->getResponse()->getContent(), true)['done'] ?? null);
    }
}
