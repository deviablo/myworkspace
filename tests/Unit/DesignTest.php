<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The rules of the design that a program can check */
final class DesignTest extends TestCase
{
    /** The email editor and the search are no windows with a title row */
    private const WINDOWS = ['cal/EventForm.vue' => true, 'components/AppDialog.vue' => true, 'components/SpotSearch.vue' => false, 'mail/ComposeWindow.vue' => false];
    private const TYPE = ['10', '10.5', '11', '12', '13', '14', '15', '16', '17', '18', '19', '20', '22', '24', '26', '28', '30', '32', '34', '42', '48'];

    private static function root(): string { return \dirname(__DIR__, 2).'/assets/'; }

    private static function styles(): string
    {
        return implode("\n", array_map(static fn (string $f) => (string) file_get_contents($f), glob(self::root().'styles/*.css') ?: []));
    }

    public function testEveryWindowHasTheSameParts(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().'app', \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!$f instanceof \SplFileInfo || 'vue' !== $f->getExtension()) {
                continue;
            }
            $vue = (string) file_get_contents($f->getPathname());
            if (str_contains($vue, 'role="dialog"')) {
                $name = substr($f->getPathname(), \strlen(self::root().'app/'));
                $found[$name] = 1 === preg_match('~<div class="dh">\s*<b\b.*?</b>\s*<IconButton\b[^>]* icon="x".*?</div>.*<div[^>]* class="db\b.*<div[^>]* class="df\b~s', $vue);
            }
        }
        ksort($found);
        self::assertSame(self::WINDOWS, $found, 'New windows use AppDialog');
    }

    public function testWindowPartsAreStyledTogether(): void
    {
        preg_match_all('/[^{},;]*\.(?:dh|df)\b[^{},;]*/', str_replace(':is(.dlg, .k-pop)', ':is(all)', (string) preg_replace('~/\*.*?\*/~s', '', self::styles())), $m);
        self::assertNotEmpty($m[0]);
        $single = array_filter(array_map(trim(...), $m[0]), static fn (string $s) => !str_contains($s, ':is(all) ') && '.k-pop .dh b.off' !== $s);
        self::assertSame([], array_values($single), 'Title row and buttons look the same in every window');
    }

    /** Tiles for several of a group are the only checkboxes */
    public function testOnOrOffIsASwitch(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().'app', \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f instanceof \SplFileInfo && 'vue' === $f->getExtension() && str_contains((string) file_get_contents($f->getPathname()), 'type="checkbox"')) {
                $found[] = $f->getFilename();
            }
        }
        sort($found);
        self::assertSame(['BookingDialogs.vue', 'ComponentsView.vue'], $found, 'On or off is a SwitchRow');
    }

    public function testNoNewTypeSizes(): void
    {
        preg_match_all('/font-size: ?([\d.]+)px/', self::styles(), $m);
        self::assertSame([], array_values(array_diff($m[1], self::TYPE)));
    }
}
