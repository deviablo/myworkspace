<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\Translation\TranslatorInterface;

final class Agent
{
    public function __construct(private readonly TranslatorInterface $t) {}

    public function label(string $ua): string
    {
        $b = match (true) {
            str_contains($ua, 'Firefox') => 'Firefox',
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Chrome') => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => 'Browser',
        };
        $o = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => $this->t->trans('agent.unknown'),
        };

        return $this->t->trans('agent.label', ['%browser%' => $b, '%system%' => $o]);
    }

    public static function mobile(string $ua): bool
    {
        return (bool) preg_match('/iPhone|Android|iPad|Mobile/', $ua);
    }
}
