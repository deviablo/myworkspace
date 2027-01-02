<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Proof that a form comes from here, for pages without sign-in: signed and time-limited.
 * It needs no session, otherwise every visit by a stranger would create one in the database.
 */
final class Stamp
{
    private const SECONDS = 7200;

    public function __construct(#[Autowire('%kernel.secret%')] #[\SensitiveParameter] private readonly string $secret) {}

    public function make(string $what): string { return $this->sign($what, time() + self::SECONDS); }

    public function ok(string $what, string $stamp): bool
    {
        $until = (int) strtok($stamp, '.');

        return $until > time() && hash_equals($this->sign($what, $until), $stamp);
    }

    private function sign(string $what, int $until): string { return $until.'.'.hash_hmac('sha256', $what.'|'.$until, 'form|'.$this->secret); }
}
