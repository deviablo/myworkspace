<?php

declare(strict_types=1);

namespace App\Service;

final class Full extends \RuntimeException
{
    /** @param int $mb how much would be allowed, for messages with %mb% */
    public function __construct(string $message, public readonly int $mb = 0) { parent::__construct($message); }
}
