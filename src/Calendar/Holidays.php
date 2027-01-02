<?php

declare(strict_types=1);

namespace App\Calendar;

/** Calculated without network access. The workspace's federal state is the employer's location. */
final class Holidays
{
    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /** @return array<string, string> Y-m-d => key; the names are in assets/app/i18n */
    public static function forYear(int $y, string $state): array
    {
        $key = $y.'|'.$state;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $e = self::easter($y);
        $d = static fn (int $offset) => $e->modify(($offset >= 0 ? '+' : '').$offset.' days')->format('Y-m-d');
        $f = static fn (int $m, int $day) => \sprintf('%04d-%02d-%02d', $y, $m, $day);
        $in = static fn (string ...$states) => \in_array($state, $states, true);

        $h = [
            $f(1, 1) => 'new_year',
            $d(-2) => 'good_friday',
            $d(1) => 'easter_monday',
            $f(5, 1) => 'labour_day',
            $d(39) => 'ascension',
            $d(50) => 'whit_monday',
            $f(10, 3) => 'unity_day',
            $f(12, 25) => 'christmas_1',
            $f(12, 26) => 'christmas_2',
        ];
        if ($in('Baden-Württemberg', 'Bayern', 'Sachsen-Anhalt')) {
            $h[$f(1, 6)] = 'epiphany';
        }
        if ($in('Berlin', 'Mecklenburg-Vorpommern') && $y >= 2019) {
            $h[$f(3, 8)] = 'womens_day';
        }
        if ($in('Brandenburg')) {
            $h[$d(0)] = 'easter_sunday';
            $h[$d(49)] = 'whit_sunday';
        }
        if ($in('Baden-Württemberg', 'Bayern', 'Hessen', 'Nordrhein-Westfalen', 'Rheinland-Pfalz', 'Saarland')) {
            $h[$d(60)] = 'corpus_christi';
        }
        if ($in('Saarland', 'Bayern')) {
            $h[$f(8, 15)] = 'assumption';
        }
        if ($in('Thüringen') && $y >= 2019) {
            $h[$f(9, 20)] = 'childrens_day';
        }
        if ($in('Brandenburg', 'Bremen', 'Hamburg', 'Mecklenburg-Vorpommern', 'Niedersachsen', 'Sachsen', 'Sachsen-Anhalt', 'Schleswig-Holstein', 'Thüringen')) {
            $h[$f(10, 31)] = 'reformation_day';
        }
        if ($in('Baden-Württemberg', 'Bayern', 'Nordrhein-Westfalen', 'Rheinland-Pfalz', 'Saarland')) {
            $h[$f(11, 1)] = 'all_saints';
        }
        if ($in('Sachsen')) {
            // Buß- und Bettag: the Wednesday before 23 November
            $b = new \DateTimeImmutable($f(11, 23));
            $b = $b->modify('-'.((((int) $b->format('N')) + 4) % 7 ?: 7).' days');
            $h[$b->format('Y-m-d')] = 'repentance_day';
        }
        ksort($h);

        return self::$cache[$key] = $h;
    }

    public static function isHoliday(\DateTimeImmutable $day, string $state): bool
    {
        return isset(self::forYear((int) $day->format('Y'), $state)[$day->format('Y-m-d')]);
    }

    /** Easter Sunday by the Meeus/Jones/Butcher algorithm (avoids the "calendar" extension) */
    public static function easter(int $y): \DateTimeImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(\sprintf('%04d-%02d-%02d', $y, $month, $day));
    }
}
