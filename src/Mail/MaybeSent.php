<?php

declare(strict_types=1);

namespace App\Mail;

use Symfony\Component\Mailer\Exception\TransportException;

/** The mail was handed over but never confirmed: it may have arrived */
final class MaybeSent extends TransportException {}
