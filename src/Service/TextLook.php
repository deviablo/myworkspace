<?php

declare(strict_types=1);

namespace App\Service;

/** Only the name of a colour or size is stored; the UI picks the matching shade for light and dark. */
final class TextLook
{
    /** How they arrive in emails, where the background is almost always white */
    public const COLORS = ['gray' => '#6b6862', 'red' => '#c0392b', 'orange' => '#b85c00', 'green' => '#2e7d4f', 'blue' => '#2563a8', 'purple' => '#7a4fb5'];
    public const SIZES = ['small' => '12px', 'large' => '18px'];

    /** Only known values survive on <span>; $any also allows custom colours (#rrggbb) */
    public static function keep(string $html, bool $any = false, bool $sizes = false): string
    {
        return (string) preg_replace_callback('#<span\b([^>]*)>#i', static function (array $m) use ($any, $sizes): string {
            $out = '';
            if (preg_match('#\sdata-color="([^"]*)"#', $m[1], $c) && (isset(self::COLORS[$c[1]]) || ($any && preg_match('/^#[0-9a-f]{6}$/D', $c[1])))) {
                $out .= ' data-color="'.$c[1].'"';
            }
            if ($sizes && preg_match('#\sdata-size="([^"]*)"#', $m[1], $s) && isset(self::SIZES[$s[1]])) {
                $out .= ' data-size="'.$s[1].'"';
            }

            return '<span'.$out.'>';
        }, $html);
    }

    public static function inline(string $html): string
    {
        return (string) preg_replace_callback('#<span\b([^>]*)>#i', static function (array $m): string {
            $css = preg_match('#\sdata-color="([^"]*)"#', $m[1], $c) ? 'color:'.(self::COLORS[$c[1]] ?? $c[1]).';' : '';
            $css .= preg_match('#\sdata-size="([^"]*)"#', $m[1], $s) && isset(self::SIZES[$s[1]]) ? 'font-size:'.self::SIZES[$s[1]].';' : '';

            return '' === $css ? '<span>' : '<span style="'.$css.'">';
        }, $html);
    }
}
