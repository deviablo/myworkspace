<?php

declare(strict_types=1);

namespace App\Install;

/** The database contains migrations this program does not have: a different program or a newer version. */
final class UnknownDatabase extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('system.other_database');
    }
}
