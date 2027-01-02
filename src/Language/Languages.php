<?php

declare(strict_types=1);

namespace App\Language;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

final class Languages
{
    public const ALL = ['de', 'en'];
    private const COOKIE = 'ws_lang';

    public static function valid(mixed $l): bool { return \in_array($l, self::ALL, true); }

    public static function wanted(Request $r): string
    {
        foreach ([$r->query->all()['lang'] ?? null, $r->cookies->all()[self::COOKIE] ?? null] as $l) {
            if (self::valid($l)) {
                return $l;
            }
        }

        return $r->getPreferredLanguage(['en', 'de']) ?? 'en';
    }

    public static function remember(string $l): Cookie
    {
        return Cookie::create(self::COOKIE, $l, new \DateTimeImmutable('+1 year'), '/', null, null, true, false, Cookie::SAMESITE_LAX);
    }
}
