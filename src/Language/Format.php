<?php

declare(strict_types=1);

namespace App\Language;

use Symfony\Contracts\Translation\TranslatorInterface;

/** English means British: "12 January 2027", 24-hour clock. */
final class Format
{
    public function __construct(private readonly TranslatorInterface $t) {}

    /** "Tuesday, 12 January" */
    public function day(\DateTimeInterface $d, ?string $lang = null): string { return $this->fill('date.day', $d, $lang); }
    public function date(\DateTimeInterface $d, ?string $lang = null): string { return $this->fill('date.date', $d, $lang); }
    /** "Tuesday, 12 January 2027" */
    public function full(\DateTimeInterface $d, ?string $lang = null): string { return $this->fill('date.full', $d, $lang); }

    public static function span(int $start, int $minutes): string
    {
        return self::clock($start).'–'.self::clock($start + $minutes);
    }
    public static function clock(int $minutes): string { return \sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60); }

    public function months(\DateTimeInterface $from, \DateTimeInterface $to): string
    {
        $names = explode(',', $this->t->trans('date.months'));
        $name = static fn (\DateTimeInterface $d) => $names[(int) $d->format('n') - 1];
        if ($from->format('Y-m') === $to->format('Y-m')) {
            return $name($to).' '.$to->format('Y');
        }

        return $name($from).($from->format('Y') === $to->format('Y') ? '' : ' '.$from->format('Y')).' – '.$name($to).' '.$to->format('Y');
    }

    public function duration(int $minutes, ?string $lang = null): string
    {
        if ($minutes < 60) {
            return $this->t->trans('date.minutes', ['%count%' => $minutes], null, $lang);
        }
        $h = (string) ($minutes / 60);

        return $this->t->trans('date.hours', ['%count%' => $minutes / 60, '%hours%' => 'de' === ($lang ?? $this->t->getLocale()) ? str_replace('.', ',', $h) : $h], null, $lang);
    }

    /**
     * @param list<int> $days 0 = Monday
     */
    public function weekdays(array $days, ?string $lang = null): string
    {
        $names = explode(',', $this->t->trans('date.weekdays', [], null, $lang));

        return implode(', ', array_map(static fn (int $d) => $names[$d], $days));
    }

    private function fill(string $key, \DateTimeInterface $d, ?string $lang): string
    {
        $pick = fn (string $list, int $i) => explode(',', $this->t->trans($list, [], null, $lang))[$i];

        return $this->t->trans($key, ['%weekday%' => $pick('date.weekdays', (int) $d->format('N') - 1), '%day%' => $d->format('j'), '%month%' => $pick('date.months', (int) $d->format('n') - 1), '%year%' => $d->format('Y')], null, $lang);
    }
}
