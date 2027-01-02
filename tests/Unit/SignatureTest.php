<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Mail\Signature;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    private static function png(int $w = 20, int $h = 10): string
    {
        $i = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($i);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function testPlainSignaturesStayAsTheyWere(): void
    {
        self::assertSame("Anna <Chefin>\nFirma", Signature::clean(" Anna <Chefin>\nFirma "));
        self::assertSame('<p>Anna &lt;Chefin&gt;</p><p>Firma</p>', Signature::html("Anna <Chefin>\nFirma"));
        self::assertSame('<div>--<br><p style="margin:0">Anna</p><p style="margin:0"><br></p><p style="margin:0">Firma</p></div>', Signature::mail("Anna\n\nFirma"));
        self::assertSame(['', '', ''], [Signature::mail(''), Signature::clean('<p></p>'), Signature::mail('<p></p>')]);
    }

    public function testLookAndLogoReachTheMail(): void
    {
        $src = self::png(40, 20);
        $s = Signature::clean('<p><strong>Anna</strong> <span data-color="red"><span data-size="large">Kern</span></span> <span data-color="#12ab34">X</span></p><img src="'.$src.'" alt="Logo" width="100" height="999"><p><a href="tel:+49221123">Anruf</a></p>');
        $m = str_replace('&#43;', '+', Signature::mail($s));
        foreach (['<strong>Anna</strong>', 'color:#c0392b;', 'font-size:18px;', 'color:#12ab34;', 'src="'.$src.'" width="100" height="50" alt="Logo"', 'href="tel:+49221123"'] as $x) {
            self::assertStringContainsString($x, $m);
        }
        self::assertStringNotContainsString('data-', $m);
        self::assertSame($s, Signature::clean($s), 'Saving again changes nothing');
        self::assertSame("Anna Kern X\nAnruf", Signature::text($s));
    }

    public function testNothingForeignGetsThrough(): void
    {
        $bad = '<p onclick="x()"><script>alert(1)</script><span data-color="red;background:url(//x)" data-size="9" style="position:fixed">A</span><a href="javascript:alert(1)">b</a></p>'
            .'<img src="https://fremd.example/zaehler.png"><img src="data:image/svg+xml;base64,PHN2Zz4="><img src="data:image/png;base64,'.base64_encode('kein Bild').'"><iframe src="//x"></iframe>';
        $s = Signature::clean($bad);
        foreach (['onclick', 'script', 'url(', 'style', 'javascript', '<img', 'iframe', 'fremd'] as $x) {
            self::assertStringNotContainsString($x, $s);
        }
        self::assertStringContainsString('A', $s);
        $two = Signature::clean('<p>A</p><img src="'.self::png().'" width="9000"><img src="'.self::png().'">');
        self::assertSame(1, substr_count($two, '<img'));
        self::assertStringContainsString('width="400" height="200"', $two);
    }

    public function testLogoOnlyAsItsOwnElement(): void
    {
        $s = Signature::clean('<p>A <a href=\'https://x.example/<img src="'.self::png().'">\'>Link</a></p>');
        self::assertStringNotContainsString('<img', $s);
        self::assertStringContainsString('A ', $s);
        self::assertSame('<p>Anna</p>', Signature::clean('<p>Anna</p>'.str_repeat('<p></p>', 9000)));
    }

    public function testTooLongIsRefused(): void
    {
        $this->expectExceptionMessage('admin.signature_long');
        Signature::clean('<p>'.str_repeat('a', Signature::MAX_TEXT + 1).'</p>');
    }
}
