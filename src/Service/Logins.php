<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;

final class Logins
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public static function plain(string $s): string
    {
        $s = \Normalizer::normalize(mb_strtolower(trim($s)), \Normalizer::FORM_D) ?: '';
        $s = (string) preg_replace(['/([aou])\x{308}/u', '/\x{DF}/u', '/\p{Mn}+/u'], ['$1e', 'ss', ''], $s);

        return substr((string) preg_replace('/[^a-z0-9._-]/', '', $s), 0, 40);
    }

    public static function valid(string $login): bool { return 1 === preg_match('/^[a-z0-9._-]{2,40}$/', $login); }

    public function suggest(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = self::plain($parts[0]);
        $last = \count($parts) > 1 ? self::plain($parts[\count($parts) - 1]) : '';
        $full = '' !== $last ? substr($first.'.'.$last, 0, 36) : substr($first, 0, 36);
        if ('' === trim($full, '.')) {
            return '';
        }
        foreach ([$first, $full] as $x) {
            if (self::valid($x) && !$this->taken($x)) {
                return $x;
            }
        }
        for ($n = 2; $this->taken($full.$n); ++$n);

        return $full.$n;
    }

    public function taken(string $login, Member|Invitation|null $self = null): bool
    {
        $m = $this->em->getRepository(Member::class)->findOneBy(['login' => $login]);
        $i = $this->em->getRepository(Invitation::class)->findOneBy(['login' => $login, 'resetFor' => null]);

        return (null !== $m && $m !== $self) || (null !== $i && $i !== $self);
    }
}
