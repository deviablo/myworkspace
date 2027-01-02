<?php

declare(strict_types=1);

/*
 * Sends the largest allowed mail, or works through the outbox, in a separate process with its memory_limit:
 * outbox-run.php send|retry <account> <person>. Prints the result; if memory runs out, it ends without one.
 */
require __DIR__.'/../../vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(__DIR__.'/../../.env');
$k = new App\Kernel('test', false);
$k->boot();
$c = $k->getContainer()->get('test.service_container');
$em = $c->get(Doctrine\ORM\EntityManagerInterface::class);
$mail = $c->get(App\Mail\MailService::class);
if ('retry' === $argv[1]) {
    echo 'raus: ', $mail->retryOutbox(), "\n";
    exit;
}
$me = $em->find(App\Entity\Member::class, (int) $argv[3]);
$const = static fn (string $n): int => (new ReflectionClassConstant(App\Mail\MailService::class, $n))->getValue();
$left = min($const('MAX_MAIL'), intdiv(ini_parse_quantity((string) ini_get('memory_limit')) - $const('BASE'), $const('COPIES'))) - 100;
$ids = [];
for (; $left > 0; $left -= 20_000_000) {
    $ids[] = $mail->storeUpload($me, random_bytes(min($left, 20_000_000)), 'a.bin', 'application/octet-stream')['id'];
}
$r = $mail->send($em->find(App\Entity\MailAccount::class, (int) $argv[2]), $me, ['to' => ['kunde@example.de'], 'cc' => [], 'bcc' => ['blind@example.de'], 'subject' => 'Groß', 'html' => 'x', 'attachments' => $ids]);
$mail->release($me, $ids, false);
echo $r['sent'] ? 'gesendet' : $r['error'], "\n";
