<?php

declare(strict_types=1);

namespace App\Mail;

final class Busy extends \DomainException
{
    public function __construct(public readonly string $who)
    {
        parent::__construct('mail.busy');
    }
}
