<?php

declare(strict_types=1);

namespace App\Mail;

use App\Service\TextLook;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** The logo is part of the text itself, so it is included in backups and moves. Plain text is valid too. */
final class Signature
{
    public const MAX_TEXT = 4000;
    /** The browser scales it down first; more only arrives if someone sends it directly */
    public const MAX_LOGO = 200_000;
    private const WIDEST = 400;

    /** @throws \InvalidArgumentException with a key from translations/ */
    public static function clean(string $s): string
    {
        if (!self::rich($s)) {
            $s = trim($s);
            if (mb_strlen($s) > self::MAX_TEXT) {
                throw new \InvalidArgumentException('admin.signature_long');
            }

            return $s;
        }
        $out = self::filter($s);
        $out = preg_replace('#(?:<p>(?:<br ?/?>|\s)*+</p>)++$#', '', $out) ?? $out;
        if (mb_strlen(self::text($out)) > self::MAX_TEXT || \strlen($out) > self::MAX_LOGO * 2) {
            throw new \InvalidArgumentException('admin.signature_long');
        }

        return '' === self::text($out) && !str_contains($out, '<img') ? '' : $out;
    }

    public static function html(string $s): string
    {
        return self::rich($s) ? self::filter($s) : ('' === $s ? '' : implode('', array_map(static fn (string $l) => '<p>'.htmlspecialchars($l, \ENT_QUOTES).'</p>', preg_split('/\R/', $s) ?: [])));
    }

    public static function mail(string $s): string
    {
        $h = self::html(trim($s));
        if ('' === self::text($h) && !str_contains($h, '<img')) {
            return '';
        }
        $h = str_replace('<p></p>', '<p><br></p>', TextLook::inline($h));

        return '<div>--<br>'.str_replace(['<p>', '<img '], ['<p style="margin:0">', '<img style="max-width:100%;height:auto;border:0" '], $h).'</div>';
    }

    public static function text(string $s): string
    {
        return self::rich($s) ? trim((string) preg_replace('/[^\S\n]+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('#</p>|<br\b[^>]*>#i', "\n", self::withoutLogo($s))), \ENT_QUOTES | \ENT_HTML5))) : $s;
    }

    private static function rich(string $s): bool { return 1 === preg_match('/^\s*<(?:p|div|img|br|span)\b/i', $s); }

    private static function withoutLogo(string $s): string { return (string) preg_replace('/<img\b[^>]*+>/i', '', $s); }

    private static function filter(string $s): string
    {
        // Take the logo out first: the sanitizer fails on addresses that long. Only an element we built ourselves is put back
        $logo = '';
        $mark = 'logo'.bin2hex(random_bytes(8));
        // Element by element, so that an image inside another attribute's value does not count as one
        $s = (string) preg_replace_callback('/<([a-z]++)((?:"[^"]*+"|\'[^\']*+\'|[^"\'>]++)*+)>/i', static function (array $m) use (&$logo, $mark): string {
            if ('img' !== strtolower($m[1])) {
                return $m[0];
            }
            if ('' !== $logo || '' === $logo = self::logo($m[2])) {
                return '';
            }

            return $mark;
        }, $s);
        $cfg = (new HtmlSanitizerConfig())->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])->withMaxInputLength(200_000);
        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's'] as $el) {
            $cfg = $cfg->allowElement($el);
        }
        $cfg = $cfg->allowElement('a', ['href'])->allowElement('span', ['data-color', 'data-size'])->blockElement('div')->forceAttribute('a', 'target', '_blank')->forceAttribute('a', 'rel', 'noopener noreferrer');

        return str_replace($mark, $logo, TextLook::keep((new HtmlSanitizer($cfg))->sanitize($s), true, true));
    }

    private static function logo(string $attributes): string
    {
        if (!preg_match('/\ssrc="data:image\/(png|jpeg);base64,([A-Za-z0-9+\/=]++)"/', $attributes, $m)) {
            return '';
        }
        $bytes = (string) base64_decode($m[2], true);
        $info = '' === $bytes || \strlen($bytes) > self::MAX_LOGO ? false : @getimagesizefromstring($bytes);
        if (false === $info || $info[0] < 1 || $info[1] < 1 || $info[0] > 2000 || $info[1] > 2000 || ('png' === $m[1] ? \IMAGETYPE_PNG : \IMAGETYPE_JPEG) !== $info[2]) {
            return '';
        }
        $width = preg_match('/\swidth="(\d{1,4})"/', $attributes, $w) ? (int) $w[1] : $info[0];
        $width = max(16, min(self::WIDEST, $width));
        $alt = preg_match('/\salt="([^"]*)"/', $attributes, $a) ? mb_substr(html_entity_decode($a[1], \ENT_QUOTES | \ENT_HTML5), 0, 100) : '';

        // Explicit height: Outlook shows the image at full size otherwise
        return '<img src="data:image/'.$m[1].';base64,'.base64_encode($bytes).'" width="'.$width.'" height="'.max(1, (int) round($width * $info[1] / $info[0])).'" alt="'.htmlspecialchars($alt, \ENT_QUOTES).'">';
    }
}
