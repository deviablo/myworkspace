<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    public function testEveryColorStaysReadable(): void
    {
        $colors = [...Theme::PRESETS, '#ffffff', '#000000', '#ffff00', '#f5d90a', '#00ff00', '#7fffd4', '#ff00ff', '#808080', '#0000ff', '#1c1c1a', '#fdeee7'];
        for ($i = 0; $i < 200; ++$i) {
            $colors[] = sprintf('#%06x', random_int(0, 0xFFFFFF));
        }
        foreach ($colors as $c) {
            $v = Theme::vars($c);
            foreach (['light' => '#ffffff', 'dark' => '#1c1c1a'] as $mode => $bg) {
                $x = $v[$mode];
                self::assertGreaterThanOrEqual(3.0, Theme::contrast($x['--accent'], $bg), "$c $mode marker");
                self::assertGreaterThanOrEqual(4.5, Theme::contrast($x['--accent-ink'], $bg), "$c $mode text");
                self::assertGreaterThanOrEqual(4.5, Theme::contrast($x['--rail-on'], $x['--rail-on-bg']), "$c $mode active menu item");
                self::assertGreaterThanOrEqual(3.0, Theme::contrast($x['--on-accent'], $x['--accent']), "$c $mode text on buttons");
            }
            self::assertGreaterThanOrEqual(4.5, Theme::contrast($v['light']['--toast-link'], '#262624'), "$c toast link");
        }
    }

    public function testNoFixedAccentAnywhere(): void
    {
        self::assertStringStartsWith(':root{--accent:#e95420;', Theme::css(Theme::DEFAULT));
        self::assertSame(Theme::css(Theme::DEFAULT), Theme::css('rot; } body { display:none'));
        $root = \dirname(__DIR__, 2);
        foreach ([...(array) glob($root.'/assets/styles/*.css'), ...(array) glob($root.'/assets/app/*/*.vue'), ...(array) glob($root.'/assets/app/*.vue'), ...(array) glob($root.'/templates/{*,*/*}.twig', GLOB_BRACE), ...(array) glob($root.'/src/{*,*/*,*/*/*}.php', GLOB_BRACE), $root.'/public/sw.js'] as $f) {
            if (str_ends_with((string) $f, '/Service/Theme.php') || str_ends_with((string) $f, '/Entity/WorkspaceSettings.php')) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/--(accent|accent-\w+|on-accent|group|rail-on|rail-on-bg|rail-mark|toast-link)\s*:|#(e95420|d4491a|fdeee7|b23c11|ff9a70|f2703f|c7410f|f08a5d)/i', (string) file_get_contents((string) $f), (string) $f);
        }
        self::assertStringStartsWith(':root{--accent:', Theme::css('#2f6fdb'));
    }
}
