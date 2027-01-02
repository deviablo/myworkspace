<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Service\AppIcon;

final class WebAppTest extends WorkspaceTestCase
{
    public function testManifestAndIconsWorkWithoutLogin(): void
    {
        $this->client->request('GET', '/manifest.webmanifest');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/manifest+json');
        $m = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['My Workspace', 'My Workspace'], [$m['name'], $m['short_name']]);
        self::assertSame('standalone', $m['display']);
        self::assertSame('/', $m['start_url']);
        // Android would colour the bar at the very bottom with it, even in dark mode
        self::assertArrayNotHasKey('theme_color', $m);
        self::assertCount(4, $m['icons']);
        self::assertSame(['Neuer Termin', 'Neue Aufgabe', 'Neue Notiz', 'Neue E-Mail'], array_column($m['shortcuts'], 'name'));
        self::assertSame(['/calendar?new=1', '/tasks?new=1', '/notes?new=1', '/mail?new=1'], array_column($m['shortcuts'], 'url'));

        foreach ([...array_column($m['icons'], 'src'), '/app-symbol/apple-180.png'] as $src) {
            $this->client->request('GET', $src);
            self::assertResponseIsSuccessful();
            $info = (array) getimagesizefromstring((string) file_get_contents($this->client->getResponse()->getFile()->getPathname()));
            $size = (int) preg_replace('/\D/', '', (string) preg_replace('/\.png.*$/', '', (string) strrchr((string) parse_url($src, \PHP_URL_PATH), '-')));
            self::assertSame([$size, $size, 'image/png'], [$info[0], $info[1], $info['mime']]);
        }
        $this->client->request('GET', '/app-symbol/badge-96.png');
        self::assertResponseIsSuccessful();
        self::assertSame([96, 96], \array_slice((array) getimagesizefromstring((string) $this->client->getResponse()->getContent()), 0, 2));
        $this->client->request('GET', '/app-symbol/any-77.png');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPagesLinkTheManifest(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorExists('link[rel="manifest"][href="/manifest.webmanifest"]');
        self::assertSelectorExists('link[rel="apple-touch-icon"]');

        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->client->request('GET', '/settings/app');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('link[rel="manifest"]');
    }

    /** Free-standing for Windows, Linux and the tab, full-bleed for Apple and Android; the upper plate uses the workspace colour */
    public function testIconShapes(): void
    {
        foreach (['#e95420', '#2f6fdb', '#ffffff', '#000000'] as $accent) {
            foreach (AppIcon::KINDS as $kind) {
                $png = AppIcon::render($kind, 48, $accent);
                $at = self::pixels($png, 48);
                $corner = $at(0, 0)[3];
                self::assertSame('any' === $kind ? 0 : 255, $corner, "$kind $accent corner");
                self::assertSame(255, $at(24, 14)[3], "$kind $accent centre");
            }
            $svg = simplexml_load_string(AppIcon::svg($accent));
            self::assertNotFalse($svg);
        }
        [$r, , $b] = self::pixels(AppIcon::render('any', 48, '#2f6fdb'), 48)(24, 25);
        self::assertGreaterThan($r + 40, $b, 'Blue when the workspace is blue');
        [$r, , $b] = self::pixels(AppIcon::render('any', 48), 48)(24, 25);
        self::assertGreaterThan($b + 40, $r, 'Orange by default');
        self::assertStringEqualsFile(\dirname(__DIR__, 2).'/public/favicon.svg', AppIcon::svg());
    }

    /** @return callable(int, int): array<int, int> */
    private static function pixels(string $png, int $size): callable
    {
        $raw = (string) gzuncompress(substr($png, (int) strpos($png, 'IDAT') + 4, (int) unpack('N', substr($png, (int) strpos($png, 'IDAT') - 4, 4))[1]));

        return static fn (int $x, int $y): array => array_values(unpack('C4', substr($raw, $y * ($size * 4 + 1) + 1 + $x * 4, 4)) ?: []);
    }

    public function testOfflinePage(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $this->ok('PUT', '/api/admin/settings', ['accent' => '#2f6fdb']);
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/offline', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('--accent:#2f6fdb', $html);
        self::assertSelectorTextSame('h1', 'Keine Verbindung');
        self::assertStringStartsWith('data:', (string) $crawler->filter('img')->attr('src'));
        self::assertDoesNotMatchRegularExpression('/(?:src|href)="(?!data:)/', $html);
        self::assertStringContainsString("default-src 'none'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        $this->client->loginUser($anna);
        $this->ok('PUT', '/api/account/language', ['language' => 'en']);
        $this->client->getCookieJar()->expire('lang');
        $this->client->request('GET', '/offline');
        self::assertSelectorTextSame('h1', 'No connection');
    }
}
