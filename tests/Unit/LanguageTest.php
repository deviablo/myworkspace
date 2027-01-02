<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Calendar\Holidays;
use App\Entity\WorkspaceSettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Both languages have the same texts, and none is hard-coded in the program. */
final class LanguageTest extends TestCase
{
    /** Allowed: sample data, development-only components, federal states as proper names, detection of German quotes and folder names */
    private const FINE = ['assets/app/views/ComponentsView.vue', 'src/Calendar/Holidays.php', 'src/Command/DemoDataCommand.php', 'src/Entity/WorkspaceSettings.php', 'src/Mail/MailHistory.php', 'src/Mail/ImapGateway.php'];

    private const GERMAN = '/[äöüßÄÖÜ„]|\b(?:der|das|und|nicht|kein|keine|bitte|Bitte|ist|sind|wird|wurde|dein|deine|noch|mit|oder|Abbrechen|Absagen|Abmelden|Anmelden|Adresse|Aufgaben?|Bearbeiten|Beginn|Datei|Dauer|Einladen|Einstellungen|Entfernen|Entwurf|Erledigt|Fertig|Geteilt|Gesendet|Heute|Kalender|Kontakte?|Kopieren|Meldung|Mitglied|Monat|Morgen|Neue?r?|Nie|Notiz(?:en)?|Ohne|Ordner|Ort|Papierkorb|Passwort|Postfach|Privat|Seite|Speichern|Suchen|(?<!-)Tage?|Termine?|Titel|Uhr|Weiter|Woche|Zugang)\b/u';

    private static function root(): string { return \dirname(__DIR__, 2).'/'; }

    /** @return list<string> */
    private static function files(string $dir, string $ext): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().$dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f instanceof \SplFileInfo && preg_match('/\.(?:'.$ext.')$/', $f->getFilename())) $out[] = substr($f->getPathname(), \strlen(self::root()));
        }
        sort($out);

        return $out;
    }

    /** @return array<string, list<string>> key => forms of a text */
    private static function dictionary(string $lang, string $area): array
    {
        $out = [];
        foreach (file(self::root()."assets/app/i18n/$lang/$area.ts", \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!str_starts_with($line, '  ') || str_starts_with($line, '  //')) continue;
            self::assertSame(1, preg_match("/^  (\\w+): (\\[)?'((?:[^'\\\\]|\\\\.)*)'(?:, '((?:[^'\\\\]|\\\\.)*)')?\\]?,$/u", $line, $m), "$lang/$area: one line per text, not here: $line");
            self::assertArrayNotHasKey($m[1], $out, "$lang/$area");
            $out[$m[1]] = '' === $m[2] ? [$m[3]] : [$m[3], $m[4]];
        }

        return $out;
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/\{(\w+)\}|%(\w+)%/', $text, $m);
        $names = array_values(array_unique($m[0]));
        sort($names);

        return $names;
    }

    /** @param array<string, mixed> $a @return array<string, string> */
    private static function flat(array $a, string $at = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) $out += \is_array($v) ? self::flat($v, $at.$k.'.') : [$at.$k => (string) $v];

        return $out;
    }

    public function testInterfaceTextsMatch(): void
    {
        $areas = array_map(static fn (string $f) => basename($f, '.ts'), self::files('assets/app/i18n/de', 'ts'));
        self::assertNotEmpty($areas);
        foreach ($areas as $area) {
            $de = self::dictionary('de', $area);
            $en = self::dictionary('en', $area);
            self::assertSame(array_keys($de), array_keys($en), $area);
            foreach ($de as $k => $forms) {
                self::assertCount(\count($forms), $en[$k], "$area.$k");
                foreach ($forms as $i => $text) {
                    self::assertNotSame('', $text, "$area.$k");
                    self::assertNotSame('', $en[$k][$i], "$area.$k");
                    // The singular may omit the number ("Eine Aufgabe"), the plural may not
                    if (1 === \count($forms) || 1 === $i) self::assertSame(self::placeholders($text), self::placeholders($en[$k][$i]), "$area.$k");
                    self::assertDoesNotMatchRegularExpression('/[äöüßÄÖÜ„]/u', $en[$k][$i], "$area.$k is not translated");
                }
            }
        }
    }

    public function testEveryInterfaceTextIsUsed(): void
    {
        $code = '';
        foreach (self::files('assets/app', 'ts|vue') as $f) if (!str_contains($f, '/i18n/de/') && !str_contains($f, '/i18n/en/')) $code .= file_get_contents(self::root().$f);
        $days = array_unique([...array_merge(...array_map(static fn (string $s) => array_values(Holidays::forYear(2027, $s)), WorkspaceSettings::STATES))]);
        foreach ($days as $id) self::assertArrayHasKey($id, self::dictionary('de', 'calendar'), 'Holiday without a name');
        foreach (self::files('assets/app/i18n/de', 'ts') as $f) {
            $area = basename($f, '.ts');
            foreach (array_keys(self::dictionary('de', $area)) as $k) {
                if (\in_array($k, $days, true) || ('calendar' === $area && \in_array($k, ['sprint', 'extra'], true))) continue;
                self::assertSame(1, preg_match('/[\'"`]'.$area.'\.'.$k.'[\'"`]/', $code), "$area.$k is not used anywhere");
            }
        }
    }

    public function testServerTextsMatch(): void
    {
        $de = self::flat(Yaml::parseFile(self::root().'translations/messages.de.yaml'));
        $en = self::flat(Yaml::parseFile(self::root().'translations/messages.en.yaml'));
        self::assertSame(array_keys($de), array_keys($en));
        foreach ($de as $k => $text) {
            self::assertSame(self::placeholders($text), self::placeholders($en[$k]), $k);
            self::assertNotSame('', trim($en[$k]), $k);
            if ('language.de' !== $k) self::assertDoesNotMatchRegularExpression('/[äöüßÄÖÜ„]/u', $en[$k], "$k is not translated");
        }
    }

    public function testNoGermanTextOutsideTheDictionaries(): void
    {
        $found = [];
        foreach ([...self::files('assets', 'ts|vue'), ...self::files('templates', 'twig'), ...self::files('src', 'php')] as $f) {
            if (str_contains($f, '/i18n/') || \in_array($f, self::FINE, true)) continue;
            $hit = self::german($f, (string) file_get_contents(self::root().$f));
            if (null !== $hit) $found[$f] = $hit;
        }
        self::assertSame([], $found, 'Text belongs in assets/app/i18n or translations');
    }

    private static function german(string $file, string $code): ?string
    {
        if (str_ends_with($file, '.php')) {
            $texts = [];
            foreach (\PhpToken::tokenize($code) as $t) if ($t->is([\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE, \T_INLINE_HTML])) $texts[] = $t->text;
            $code = implode("\n", $texts);
        } else {
            $code = (string) preg_replace(['~/\*.*?\*/~s', '~<!--.*?-->~s', '~\{#.*?#\}~s', '~(?<![:"\'\w/])//[^\n]*~'], '', $code);
        }

        return preg_match('/.{0,30}(?:'.substr(self::GERMAN, 1, -2).').{0,30}/u', $code, $m) ? $m[0] : null;
    }
}
