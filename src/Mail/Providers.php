<?php

declare(strict_types=1);

namespace App\Mail;

/** Microsoft accounts require a sign-in the workspace does not support. */
final class Providers
{
    /** @return array{name: string, imap: array{0: string, 1: int, 2: string}, smtp: array{0: string, 1: int, 2: string}, appPassword: bool, refused?: bool}|null */
    public static function detect(string $address): ?array
    {
        $domain = mb_strtolower(substr((string) strrchr($address, '@'), 1));
        $p = [
            'gmail.com' => ['Gmail', ['imap.gmail.com', 993, 'ssl'], ['smtp.gmail.com', 465, 'ssl'], true],
            'googlemail.com' => ['Gmail', ['imap.gmail.com', 993, 'ssl'], ['smtp.gmail.com', 465, 'ssl'], true],
            'gmx.de' => ['GMX', ['imap.gmx.net', 993, 'ssl'], ['mail.gmx.net', 465, 'ssl'], false],
            'gmx.net' => ['GMX', ['imap.gmx.net', 993, 'ssl'], ['mail.gmx.net', 465, 'ssl'], false],
            'web.de' => ['WEB.DE', ['imap.web.de', 993, 'ssl'], ['smtp.web.de', 587, 'starttls'], false],
            't-online.de' => ['Telekom', ['secureimap.t-online.de', 993, 'ssl'], ['securesmtp.t-online.de', 465, 'ssl'], false],
            'icloud.com' => ['iCloud', ['imap.mail.me.com', 993, 'ssl'], ['smtp.mail.me.com', 587, 'starttls'], true],
            'me.com' => ['iCloud', ['imap.mail.me.com', 993, 'ssl'], ['smtp.mail.me.com', 587, 'starttls'], true],
            'yahoo.com' => ['Yahoo', ['imap.mail.yahoo.com', 993, 'ssl'], ['smtp.mail.yahoo.com', 465, 'ssl'], true],
            'yahoo.de' => ['Yahoo', ['imap.mail.yahoo.com', 993, 'ssl'], ['smtp.mail.yahoo.com', 465, 'ssl'], true],
            'posteo.de' => ['Posteo', ['posteo.de', 993, 'ssl'], ['posteo.de', 465, 'ssl'], false],
            'mailbox.org' => ['mailbox.org', ['imap.mailbox.org', 993, 'ssl'], ['smtp.mailbox.org', 465, 'ssl'], false],
        ];
        if (\in_array($domain, ['outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de', 'msn.com'], true)) {
            return ['name' => 'Microsoft', 'imap' => ['outlook.office365.com', 993, 'ssl'], 'smtp' => ['smtp.office365.com', 587, 'starttls'], 'appPassword' => false, 'refused' => true];
        }
        if (!isset($p[$domain])) {
            return null;
        }
        [$name, $imap, $smtp, $app] = $p[$domain];

        return ['name' => $name, 'imap' => $imap, 'smtp' => $smtp, 'appPassword' => $app];
    }

    private const SUFFIXES = ['co.uk', 'org.uk', 'me.uk', 'ac.uk', 'co.at', 'or.at', 'ac.at', 'com.au', 'net.au', 'org.au', 'co.nz', 'co.za', 'com.br', 'co.jp', 'or.jp', 'ne.jp', 'com.tr', 'com.pl', 'com.es', 'com.mx', 'com.ar', 'co.in', 'co.il', 'com.cn', 'com.sg', 'com.hk'];

    /**
     * What providers call themselves in the check result if it is not the domain of their mail server. Empty: Microsoft gives no name at all.
     * Never learned from received mails, because anyone can write anything there.
     */
    private const NAMES = [
        'gmail.com' => ['google.com'], 'googlemail.com' => ['google.com'], 'me.com' => ['icloud.com'],
        'ionos.de' => ['kundenserver.de'], '1und1.de' => ['kundenserver.de'], 'ionos.com' => ['kundenserver.de', 'perfora.net'], '1and1.com' => ['perfora.net'],
        'strato.de' => ['strato.de', 'strato.com'], 'office365.com' => [''], 'outlook.com' => [''],
    ];

    /** These providers check every mail and write the result below their Received header instead of above it */
    public static function checksBelow(string $imapHost): bool
    {
        return \in_array(self::domain($imapHost), ['gmail.com', 'googlemail.com', 'office365.com', 'outlook.com'], true);
    }

    /**
     * @param list<string> $parts the pieces separated by semicolons; the first names who checked
     */
    public static function vouches(string $imapHost, array $parts): bool
    {
        $own = self::domain($imapHost);
        $names = self::NAMES[$own] ?? [$own];
        $by = trim($parts[0] ?? '');
        if (\in_array('', $names, true) && preg_match('/^(?:spf|dkim|dmarc)\s*=/', $by)) {
            return true;
        }
        if (!preg_match('/^([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?:\s+\d+)?$/D', $by, $m)) {
            return false;
        }

        return null !== array_find($names, static fn (string $x) => '' !== $x && ($m[1] === $x || str_ends_with($m[1], '.'.$x)));
    }

    private static function domain(string $host): string
    {
        $l = explode('.', strtolower(trim($host, '. ')));

        return implode('.', \array_slice($l, \in_array(implode('.', \array_slice($l, -2)), self::SUFFIXES, true) ? -3 : -2));
    }
}
