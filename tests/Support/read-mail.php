<?php

declare(strict_types=1);

/* Opens a mail in a separate process with its memory_limit: read-mail.php <port> <UID>. Prints the reason if that fails, otherwise "ok". */
require __DIR__.'/../../vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->loadEnv(__DIR__.'/../../.env', testEnvs: []);
$_ENV['APP_ENV'] = 'test';
$k = new App\Kernel('test', false);
$k->boot();
$a = new App\Entity\MailAccount(null, 'shared', 'Info', 'info@firma.example', 'Firma');
$a->setServer('127.0.0.1', (int) $argv[1], 'none', '127.0.0.1', 25, 'none', 'info');
$a->setPassword('geheim');
$m = (new App\Mail\ImapGateway(new App\Security\NetGuard(true, 'test')))->message($a, 'INBOX', (int) $argv[2], false);
echo $m['problem'] ?? 'ok', ' ', count($m['attachments'] ?? []), "\n";
