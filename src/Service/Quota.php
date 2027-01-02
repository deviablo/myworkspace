<?php

declare(strict_types=1);

namespace App\Service;

use App\Install\InstallState;
use App\System\Files;
use App\System\Host;

/** How much a person may store. Counted and saved under a lock, otherwise many simultaneous requests would get past it. */
final class Quota
{
    /** Kept free on the server, otherwise database and backup fail */
    public const RESERVE = 500 * 1024 * 1024;

    public function __construct(private readonly InstallState $state) {}

    /**
     * @template T
     *
     * @param string               $who   whose space
     * @param \Closure(): list<int> $have  sizes of the existing files
     * @param string               $full  message when the limit is reached
     * @param \Closure(): T        $store
     * @param (\Closure(): (T|null))|null $again is it already there? Then it does not count
     *
     * @throws Full
     *
     * @return T
     */
    public function store(string $who, int $add, \Closure $have, int $maxBytes, int $maxFiles, string $full, \Closure $store, ?\Closure $again = null): mixed
    {
        $lock = Files::lock($this->state->paths->work().'/quota-'.$who.'.lock', true);
        try {
            if (null !== $again && null !== $there = $again()) {
                return $there;
            }
            $sizes = $have();
            if (\count($sizes) >= $maxFiles || array_sum($sizes) + $add > $maxBytes) {
                throw new Full($full);
            }
            if (!self::roomFor($add, Host::free($this->state->paths->data))) {
                throw new Full('api.no_space');
            }

            return $store();
        } finally {
            null === $lock || flock($lock, \LOCK_UN);
        }
    }

    /** @param int|null $free null = cannot be determined, then only the limits per person decide */
    public static function roomFor(int $add, ?int $free): bool { return null === $free || $free - $add >= self::RESERVE; }
}
