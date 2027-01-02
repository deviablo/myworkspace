<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Mail\MailHistory;
use PHPUnit\Framework\TestCase;

final class MailHistoryTest extends TestCase
{
    private const WORDS = ['one' => '%n% frühere Nachricht', 'many' => '%n% frühere Nachrichten', 'less' => 'Verlauf ausblenden', 'signature' => 'Signatur'];

    private static function html(string $html, string $plain = ''): string { return MailHistory::html($html, self::WORDS, $plain); }

    private static function text(string $text): string { return MailHistory::text($text, self::WORDS); }

    public function testWorkspaceReplyWithNestedQuotesAndSignatures(): void
    {
        $html = '<div>Hallo Jana,<br><br>danke, die Nachricht ist angekommen.<br><br>Viele Grüße<br>Jana</div>'
            .'<div>Jana Beispiel · Beispiel Design &lt;jana@beispiel.example&gt; schrieb am Do., 3. Dez. 2026, 19:38:</div>'
            .'<blockquote>Nochmal eine Testnachricht<br><br>--<br>Viele Grüße<br><br>Jana Beispiel<br>Geschäftsführerin'
            .'<div>Am 03.12.2026 um 13:12 schrieb Jana Beispiel:</div><blockquote>Eine Testnachricht von Postfach A zu Postfach B.</blockquote></blockquote>'
            .'<div>Beispiel Design<br>Sitz: Musterstadt</div>';
        $out = self::html($html);

        self::assertStringContainsString('2 frühere Nachrichten', $out);
        self::assertSame(2, substr_count($out, 'class="ws-card"'));
        self::assertStringContainsString('<b>Jana Beispiel · Beispiel Design</b><span class="ws-date">Do., 3. Dez. 2026, 19:38</span>', $out);
        self::assertStringContainsString('<span class="ws-date">03.12.2026 um 13:12</span>', $out);
        self::assertStringContainsString('<details class="ws-qsig"><summary>Signatur</summary>Viele Grüße', $out);
        self::assertStringNotContainsString('--', $out);
        self::assertStringNotContainsString('<blockquote', $out);
        self::assertLessThan(strpos($out, 'ws-hist'), strpos($out, 'Sitz: Musterstadt'));
        self::assertLessThan(strpos($out, 'ws-hist'), strpos($out, 'danke, die Nachricht'));
    }

    public function testLinksInPlainText(): void
    {
        $a = static fn (string $u) => '<a href="'.$u.'" target="_blank" rel="noopener noreferrer">'.$u.'</a>';
        $out = self::text('Siehe https://example.org/a?b=1&c="x (oder http://example.org/z). <b>');
        self::assertStringContainsString('Siehe '.$a('https://example.org/a?b=1&amp;c=').'"x (oder '.$a('http://example.org/z').'). &lt;b&gt;', $out);
        self::assertStringNotContainsString('<a', self::text('javascript:alert(1) und data:text/html,x'));
    }

    public function testOwnSignatureIsSetApart(): void
    {
        $out = self::html('Hallo<br><br>--<br>Anna Beispiel<br>Telefon 123');

        self::assertStringContainsString('<div class="ws-sig">Anna Beispiel<br>Telefon 123</div>', $out);
        self::assertStringNotContainsString('ws-hist', $out);
    }

    /** Google Workspace footer: the separator exists only in the plain text version */
    public function testFooterMarkedOnlyInPlainText(): void
    {
        $plain = "Ich bin ein Test\n\n-- \nMuster GmbH\nSitz: Köln\n\nkontakt@muster.example \n<mailto:kontakt@muster.example>\n";
        $foot = 'Muster GmbH<br>Sitz: Köln<br><br><a href="mailto:kontakt@muster.example">kontakt@muster.example</a>';
        self::assertStringContainsString('Ich bin ein Test', $out = self::html("Ich bin ein Test\n\n<br>\n".$foot, $plain));
        self::assertMatchesRegularExpression('#Test\s*<div class="ws-sig">\s*Muster GmbH<br>Sitz: Köln.*kontakt@muster.example</a></div>$#s', $out);
        self::assertMatchesRegularExpression('#<p>Muster GmbH<br>grüßt</p><div class="ws-sig"><div><p><b>Muster</b> GmbH<br>Sitz: Köln</p></div></div>$#', self::html('<p>Muster GmbH<br>grüßt</p><div><p><b>Muster</b> GmbH<br>Sitz: Köln</p></div>', "Muster GmbH\ngrüßt\n\n-- \nMuster GmbH\nSitz: Köln"));
        $out = self::html('<div>Ja</div><div class="gmail_quote"><div class="gmail_attr">Am 1.1.2027 um 10:00 schrieb Lena Berg:</div><blockquote class="gmail_quote">Geht das?</blockquote></div><br>'.$foot, "Ja\n\nAm 1.1.2027 um 10:00 schrieb Lena Berg:\n> Geht das?\n\n".substr($plain, 18));
        self::assertStringContainsString('<div class="ws-sig">Muster GmbH', $out);
        self::assertStringContainsString('1 frühere Nachricht', $out);
        foreach (['<p>Hallo Muster GmbH<br>Sitz: Köln</p>', '<p>Etwas anderes</p>', $foot.str_repeat(' langer Text danach', 200)] as $html) {
            self::assertStringNotContainsString('ws-sig', $r = self::html($html, $plain));
            self::assertStringNotContainsString('--', $r);
        }
    }

    public function testGmail(): void
    {
        $html = '<div dir="ltr">Passt, danke!</div><br><div class="gmail_quote gmail_quote_container"><div dir="ltr" class="gmail_attr">On Thu, Dec 3, 2026 at 7:38 PM Lena Berg &lt;lena@example.com&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote" style="margin:0px 0px 0px 0.8ex">Kannst du das prüfen?</blockquote></div>';
        $out = self::html($html);

        self::assertStringContainsString('1 frühere Nachricht', $out);
        self::assertStringContainsString('<b>Lena Berg</b><span class="ws-date">Thu, Dec 3, 2026 at 7:38 PM</span>', $out);
        self::assertStringContainsString('Kannst du das prüfen?', $out);
        self::assertStringNotContainsString('gmail_attr', $out);
    }

    public function testOutlook(): void
    {
        $html = '<div>Erledigt.</div><div id="appendonsend"></div><hr style="display:inline-block;width:98%">'
            .'<div id="divRplyFwdMsg"><b>Von:</b> Max Muster &lt;max@example.com&gt;<br><b>Gesendet:</b> Mittwoch, 2. Dezember 2026 10:15<br><b>An:</b> Team<br><b>Betreff:</b> Frage</div>'
            .'<div>Wer übernimmt das?</div>';
        $out = self::html($html);

        self::assertStringContainsString('<b>Max Muster</b><span class="ws-date">Mittwoch, 2. Dezember 2026 10:15</span>', $out);
        self::assertStringContainsString('Wer übernimmt das?</div></div></div></details>', $out);
        self::assertStringNotContainsString('<hr', $out);
    }

    public function testThunderbirdAndAppleMail(): void
    {
        $tb = self::html('<p>Gern.</p><div class="moz-cite-prefix">Am 01.12.26 um 09:00 schrieb Eva Klein:<br></div><blockquote type="cite">Termin am Freitag?</blockquote><pre class="moz-signature">Eva</pre>');
        self::assertStringContainsString('<b>Eva Klein</b><span class="ws-date">01.12.26 um 09:00</span>', $tb);

        $apple = self::html('<div>Ok</div><div><br><blockquote type="cite"><div>Am 30.11.2026 um 18:02 schrieb Tom Weber &lt;tom@example.com&gt;:</div><br><div>Hier die Unterlagen.</div></blockquote></div>');
        self::assertStringContainsString('1 frühere Nachricht', $apple);
        self::assertStringContainsString('Hier die Unterlagen.', $apple);
    }

    public function testInlineRepliesStayUntouched(): void
    {
        $html = '<div>Zu deinen Punkten:</div><blockquote>Punkt eins</blockquote><div>'.str_repeat('Meine ausführliche Antwort darauf. ', 50).'</div>';

        self::assertStringNotContainsString('ws-hist', self::html($html));
    }

    public function testPlainText(): void
    {
        $out = self::text("Danke!\n\n-- \nJan\n\nAm 01.12.2026 um 08:00 schrieb Ina Roth:\n> Hast du Zeit?\n> \n> > Ältere Frage");

        self::assertStringContainsString('2 frühere Nachrichten', $out);
        self::assertStringContainsString('<b>Ina Roth</b>', $out);
        self::assertStringContainsString('Hast du Zeit?', $out);
        self::assertStringContainsString('Ältere Frage', $out);
        self::assertStringContainsString('class="ws-sig"', $out);
        self::assertStringNotContainsString('&gt;', $out);
    }

    public function testMailCannotFakeOwnMarkup(): void
    {
        self::assertStringNotContainsString('class="ws-card"', self::html('<div class="ws-card">Hallo</div>'));
    }
}
