<?php

declare(strict_types=1);

namespace App\Mail;

final class Refused extends \RuntimeException
{
    /** @param string $message key from translations/, $why adds the server's answer */
    public function __construct(string $message, public readonly string $why = '') { parent::__construct($message); }
}
