<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use App\Entity\MailOutbox;
use App\Entity\MailSentBy;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Install\InstallState;
use App\Security\Crypto;
use App\Security\NetGuard;
use App\Service\Full;
use App\Service\Quota;
use App\System\Files;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MailService
{
    private const HIDDEN = '/(?:display\s*:\s*none|visibility\s*:\s*hidden|max-height\s*:\s*0(?:px)?\s*(?:[;!"]|$)|(?<![\w-])opacity\s*:\s*0(?:\.0+)?\s*(?:[;!"]|$))/i';
    private const CID = 'https://cid.invalid/';
    private const DATA = 'https://data.invalid/';
    /** Images that never contain code; an SVG can */
    public const PIXELS = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];
    private const MAX_HTML = 1_000_000;
    public const MAX_FILE = 25 * 1024 * 1024;
    private const MAX_MAIL = 35 * 1024 * 1024;
    private const MAX_UPLOADS = 200 * 1024 * 1024;
    /** Memory the program itself needs, and how many copies of a mail are held while sending */
    private const BASE = 48 * 1024 * 1024, COPIES = 6;
    private const DRAFT = 'X-Workspace-Draft';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ImapGateway $imap,
        private readonly DemoGateway $demo,
        private readonly NetGuard $guard,
        #[Autowire('%kernel.environment%')] private readonly string $env,
        private readonly InstallState $state,
        private readonly TranslatorInterface $t,
        private readonly Quota $quota,
    ) {}

    public function gateway(MailAccount $a): MailGateway
    {
        return $a->isDemo() && 'prod' !== $this->env ? $this->demo : $this->imap;
    }

    /** @return list<MailAccount> own mailboxes (including those set up by an admin) and shared ones with access */
    public function accounts(Member $m): array
    {
        $own = $this->em->getRepository(MailAccount::class)->findBy(['owner' => $m], ['main' => 'DESC', 'position' => 'ASC', 'id' => 'ASC']);
        $shared = array_map(static fn (SharedAccess $s) => $s->getAccount(), $this->em->getRepository(SharedAccess::class)->findBy(['member' => $m]));
        usort($shared, static fn ($a, $b) => $a->getId() <=> $b->getId());

        return [...$own, ...$shared];
    }

    public function main(Member $m): ?MailAccount
    {
        $a = $this->accounts($m)[0] ?? null;

        return null === $a || $a->isShared() ? null : $a;
    }

    public function signature(MailAccount $a, Member $m): string
    {
        return ($a->isShared() ? $this->main($m) : $a)?->getSignature() ?? $m->getSignature();
    }

    public function checkServers(MailAccount $a): ?string
    {
        try {
            $this->guard->mailServer($a->getImapHost(), $a->getImapPort(), $a->getImapSecurity(), NetGuard::IMAP);
            $this->guard->mailServer($a->getSmtpHost(), $a->getSmtpPort(), $a->getSmtpSecurity(), NetGuard::SMTP);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function canUse(Member $m, MailAccount $a): bool
    {
        if ($a->getOwner() === $m) {
            return true;
        }

        return $a->isShared() && null !== $this->em->getRepository(SharedAccess::class)->findOneBy(['account' => $a, 'member' => $m]);
    }

    /** @return list<Member> */
    public function team(MailAccount $a): array
    {
        return array_map(static fn (SharedAccess $s) => $s->getMember(), $this->em->getRepository(SharedAccess::class)->findBy(['account' => $a]));
    }

    /** No real mail has this many elements and levels. More would exhaust the memory, and that cannot be caught. */
    private static function tooTangled(string $html): bool
    {
        if (substr_count($html, '<') > 50_000) {
            return true;
        }
        $deep = 0;
        preg_match_all('#<(/?)(?!(?:p|br|hr|img|li|dt|dd|t[drh]|col|input|meta|link|area|base|wbr|option)\b)[a-z]#i', $html, $m);
        foreach ($m[1] as $end) {
            $deep = '' === $end ? $deep + 1 : max(0, $deep - 1);
            if ($deep > 1000) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sanitises the HTML of a mail: no scripts, no forms; external images are blocked until the person loads them.
     *
     * @param array<string, string>|null $pictures embedded images as data: URLs, see pictures(); null = leave references (cid:) in place
     *
     * $structure: keep classes and IDs so that the quoted history can be recognised (for display only).
     *
     * @return array{html: string, blocked: int, cut: bool} cut: shortened because it would overload the server otherwise
     */
    public function sanitize(string $html, bool $images, ?array $pictures, bool $structure = false): array
    {
        $cfg = (new HtmlSanitizerConfig())->allowSafeElements()->allowStaticElements()
            ->allowLinkSchemes(['http', 'https', 'mailto'])->allowMediaSchemes(['http', 'https', 'data', 'cid'])
            ->allowAttribute('style', '*')->allowAttribute('align', '*')->allowAttribute('width', '*')->allowAttribute('height', '*')->allowAttribute('bgcolor', '*')
            ->forceAttribute('a', 'target', '_blank')->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->blockElement('form')->dropElement('input')->dropElement('button')->dropElement('select')->dropElement('textarea')
            // Only <img> may load anything, because only there external images are blocked
            ->dropElement('video')->dropElement('audio')->dropElement('source')->dropElement('track')->dropElement('map')->dropElement('area')->blockElement('picture')
            ->dropAttribute('srcset', '*')->dropAttribute('sizes', '*')->dropAttribute('background', '*')->dropAttribute('poster', '*')->dropAttribute('ping', '*')
            ->dropAttribute('lowsrc', '*')->dropAttribute('dynsrc', '*')->dropAttribute('longdesc', '*')->dropAttribute('usemap', '*')
            ->withMaxInputLength(self::MAX_HTML);
        if ($structure) {
            $cfg = $cfg->allowAttribute('class', '*')->allowAttribute('id', '*')->allowAttribute('data-smartmail', '*');
        }
        // Set large embedded images aside for a moment, the patterns fail on them
        $data = [];
        $html = (string) preg_replace_callback('/data:image\/[a-z+.-]++;base64,[A-Za-z0-9+\/=\s]++/i', static function ($m) use (&$data) {
            $data[] = (string) preg_replace('/\s+/', '', $m[0]);

            return self::DATA.(\count($data) - 1);
        }, $html);
        $cut = \strlen($html) > self::MAX_HTML;
        if (self::tooTangled($html)) {
            $cut = true;
            $html = nl2br(htmlspecialchars(mb_strcut(trim(html_entity_decode(strip_tags(mb_strcut($html, 0, 2_000_000)))), 0, 100_000)));
        }
        // The sanitizer does not know cid: addresses and would drop embedded images
        $html = (string) preg_replace('/(<img\b[^>]*?\bsrc\s*=\s*["\']?)cid:/i', '$1'.self::CID, $html);
        $clean = (new HtmlSanitizer($cfg))->sanitize($html);
        // Styles must not load anything, not even in disguise: to the browser, \75rl(…) is the same as url(…).
        // Sizes based on the viewport height are dropped: the frame grows with the mail, which would then grow with it endlessly
        $clean = (string) preg_replace_callback('/\bstyle="([^"]*+)"/i', static function ($m) {
            $keep = array_filter(explode(';', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)), static fn (string $x) => !preg_match('/\\\\|url|image-set|src\s*\(|image\s*\(|element\s*\(|\d(?:[dsl]?v(?:h|b|max|min))\b/i', $x));

            return 'style="'.htmlspecialchars(implode(';', $keep), ENT_QUOTES).'"';
        }, $clean);
        $blocked = 0;
        $clean = (string) preg_replace_callback('/<img\b([^>]*?)\bsrc\s*=\s*"([^"]*)"([^>]*)>/i', static function ($m) use ($images, $pictures, &$blocked, $data) {
            $src = html_entity_decode($m[2]);
            if (str_starts_with($src, self::DATA)) {
                return '<img'.$m[1].'src="'.($data[(int) substr($src, \strlen(self::DATA))] ?? '').'"'.$m[3].'>';
            }
            if (str_starts_with($src, self::CID)) {
                $cid = rawurldecode(substr($src, \strlen(self::CID)));
                if (null === $pictures) {
                    return '<img'.$m[1].'src="'.htmlspecialchars('cid:'.rawurlencode($cid)).'"'.$m[3].'>';
                }

                return isset($pictures[$cid]) ? '<img'.$m[1].'src="'.$pictures[$cid].'"'.$m[3].'>' : '';
            }
            if (str_starts_with(strtolower($src), 'data:') || $images) {
                return $m[0];
            }
            ++$blocked;

            return '<img'.$m[1].'alt=""'.$m[3].' data-blocked="1">';
        }, $clean);

        return ['html' => $clean, 'blocked' => $blocked, 'cut' => $cut];
    }

    /**
     * Delivered inside the page: fetched one by one, each image would transfer the whole mail.
     *
     * @param array<string, mixed> $m
     *
     * @return array<string, string> content ID => data: URL
     */
    public static function pictures(array $m): array
    {
        $out = [];
        foreach ($m['attachments'] as $att) {
            if ($att['inline'] && \in_array($att['mime'], self::PIXELS, true)) {
                $out[$att['cid']] = 'data:'.$att['mime'].';base64,'.base64_encode($att['data']);
            }
        }

        return $out;
    }

    public static function external(string $html): int
    {
        return (int) preg_match_all('#<img\b[^>]*?\bsrc\s*=\s*["\']?\s*(?:https?:)?//#i', $html);
    }

    /**
     * Content for further writing, as a quote or a draft. Embedded images travel along as data. The browser does not load
     * external ones, but their address is kept (data-src) and is sent along again.
     *
     * @param array<string, mixed> $m message from the mailbox, with the data of its attachments
     */
    public function editable(array $m): string
    {
        if ('' === $m['html']) {
            return nl2br(htmlspecialchars((string) $m['text']));
        }
        $html = self::tame($this->sanitize($m['html'], true, null)['html']);
        $pictures = self::pictures($m);

        // A ">" within an attribute does not end the image
        return (string) preg_replace_callback('/<img\b((?:[^>"]|"[^"]*+")*?)\ssrc="([^"]*+)"((?:[^>"]|"[^"]*+")*+)>/i', static function ($x) use ($pictures) {
            $src = html_entity_decode($x[2]);
            if (str_starts_with($src, 'cid:')) {
                $data = $pictures[rawurldecode(substr($src, 4))] ?? null;

                return null === $data ? '' : '<img'.$x[1].' src="'.$data.'"'.$x[3].'>';
            }

            return str_starts_with($src, 'data:') ? $x[0] : '<img'.$x[1].' data-src="'.$x[2].'"'.$x[3].'>';
        }, $html);
    }

    /** The compose window is part of the interface: foreign styles may set fonts and spacing there, but not move or cover anything */
    private static function tame(string $html): string
    {
        // What the mail hides when read, such as its preview text, should not suddenly appear in the reply
        if (preg_match(self::HIDDEN, $html)) {
            $body = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR | \LIBXML_COMPACT)->body;
            foreach ($body?->querySelectorAll('[style]') ?? [] as $el) {
                if (preg_match(self::HIDDEN, (string) $el->getAttribute('style'))) {
                    $el->remove();
                }
            }
            $html = $body->innerHTML ?? $html;
        }

        return (string) preg_replace_callback('/\bstyle="([^"]*+)"/i', static function ($m) {
            $keep = array_filter(explode(';', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)), static fn (string $x) => !self::invisible($x) && preg_match('/^\s*(?:color|background(?:-color)?|font(?:-[a-z]+)?|text-[a-z-]+|line-height|letter-spacing|white-space|word-break|direction|margin(?:-[a-z]+)?|padding(?:-[a-z]+)?|border(?:-[a-z-]+)?|(?:max-)?(?:width|height)|vertical-align|list-style(?:-[a-z]+)?)\s*:/i', $x)
                && !preg_match('/^\s*(?:margin|text-indent)[^:]*:.*-\s*[\d.]|calc|var\(/i', $x));

            return 'style="'.htmlspecialchars(implode(';', $keep), ENT_QUOTES).'"';
        }, $html);
    }

    private static function invisible(string $x): bool
    {
        if (preg_match('/^\s*color\s*:\s*(?:transparent|(?:rgb|hsl)a?\((?:(?:[^,)]*,){3}|[^)\/]*\/)\s*0?(?:\.0+)?%?\s*\)|#(?:[0-9a-f]{3}0|[0-9a-f]{6}00)\b)/i', $x)) {
            return true;
        }

        return preg_match('/^\s*font(?:-size)?\s*:(?:.*?\s)??(\d*\.?\d+)(px|pt|em|rem|%)?/i', $x, $m) && (float) $m[1] < ['px' => 6, '' => 6, 'pt' => 5, 'em' => .4, 'rem' => .4, '%' => 40][strtolower($m[2] ?? '')];
    }

    private static function body(Email $email, string $html): void
    {
        $n = 0;
        $out = preg_replace_callback('/(<img\b[^>]*?\s)src="data:(image\/(?:png|jpeg|gif|webp|bmp));base64,([^"]*+)"/i', static function ($x) use ($email, &$n) {
            $name = 'bild-'.(++$n).'.'.substr($x[2], 6);
            $email->embed((string) base64_decode($x[3]), $name, $x[2]);

            return $x[1].'src="cid:'.$name.'"';
        }, $html) ?? $html;
        $out = (string) preg_replace('/(<img\b[^>]*?\s)data-src="/i', '$1src="', $out);
        $email->html('' === trim($out) ? ' ' : $out)->text(self::text($html));
    }

    /** @param list<string> $references */
    private static function relate(Email $email, string $to, array $references): void
    {
        // Some programs assign IDs that are strictly speaking invalid; replying still works
        $ids = array_values(array_unique(array_filter(array_map(static fn (string $x) => (string) preg_replace('/[^\x21-\x3B\x3D\x3F-\x7E]/', '', $x), [...$references, $to]))));
        if ('' !== $to && $ids) {
            $email->getHeaders()->addTextHeader('In-Reply-To', '<'.end($ids).'>');
            $email->getHeaders()->addTextHeader('References', implode(' ', array_map(static fn (string $x) => '<'.$x.'>', $ids)));
        }
    }

    /** @param list<string> $ids */
    private function sizeOf(Member $by, array $ids): int
    {
        $files = self::uploads($this->state->uploadDir().'/'.$by->getId());

        return (int) array_sum(array_map(static fn (string $id) => (int) ($files[$id]['size'] ?? 0), $ids));
    }

    /**
     * Does the mail fit into memory? Packing, encrypting and storing need several times its size, also later in the cron job. Running out
     * of memory cannot be caught, so the limit is fixed beforehand and depends only on the web space (OutboxMemoryTest).
     *
     * @throws Full
     */
    private static function checkSize(string $html, int $files): void
    {
        $memory = ini_parse_quantity((string) \ini_get('memory_limit'));
        $max = $memory > 0 ? max(1 << 20, min(self::MAX_MAIL, intdiv($memory - self::BASE, self::COPIES))) : self::MAX_MAIL;
        if ($files + intdiv(\strlen($html) * 3, 4) > $max) {
            throw new Full('mail.mail_too_big', $max >> 20);
        }
    }

    /**
     * @param list<string> $ids
     *
     * @throws \UnexpectedValueException if one is gone: better not to send than to send without it
     */
    private function attach(Email $email, Member $by, array $ids): void
    {
        foreach ($ids as $id) {
            $f = $this->upload($by, $id) ?? throw new \UnexpectedValueException('attachment missing');
            $email->attach($f['data'], $f['name'], $f['mime'] ?: 'application/octet-stream');
        }
    }

    /**
     * If the mail server cannot be reached, the mail goes to the outbox.
     *
     * @param array{to: list<string|Address>, cc: list<string|Address>, bcc: list<string|Address>, subject: string, html: string, inReplyTo?: string, references?: list<string>, attachments?: list<string>, extra?: list<array{name: string, mime: string, data: string}>} $d extra: finished parts, such as the calendar file of an invitation
     *
     * @throws \UnexpectedValueException if an attachment is gone
     * @throws Refused                   if the mail server rejects it for good
     * @throws Full                      if everything together is too big
     *
     * @return array{sent: bool, messageId: string, error?: string}
     */
    public function send(MailAccount $a, Member $by, array $d): array
    {
        [$raw, $envelope, $msgId] = $this->pack($a, $by, $d);
        if ($a->isShared()) {
            $this->em->persist(new MailSentBy($a, $msgId, $by));
            $this->em->flush();
        }
        if ($a->isDemo() && 'prod' !== $this->env) {
            $this->demo->append($a, 'Sent', $raw, true);

            return ['sent' => true, 'messageId' => $msgId];
        }
        try {
            $this->deliver($a, $raw, $envelope['rcpt']);
        } catch (\Throwable $e) {
            $no = self::refusal($e);
            if (null !== $no) {
                throw $no;
            }
            $raw = Crypto::encrypt($raw);
            // Some databases only accept small packets
            if (\strlen($raw) + 100_000 > (int) $this->em->getConnection()->fetchOne('SELECT @@max_allowed_packet')) {
                throw new Refused('mail.not_now');
            }
            $this->em->persist(new MailOutbox($a, $raw, $by, Crypto::encrypt((string) json_encode($envelope, \JSON_INVALID_UTF8_SUBSTITUTE))));
            $this->em->flush();

            return ['sent' => false, 'messageId' => $msgId, 'error' => 'mail.outbox'];
        }
        $this->fileSent($a, $raw);

        return ['sent' => true, 'messageId' => $msgId];
    }

    /**
     * The mail does not name blind copies, so all recipients are listed separately.
     *
     * @param array{to: list<string|Address>, cc: list<string|Address>, bcc: list<string|Address>, subject: string, html: string, inReplyTo?: string, references?: list<string>, attachments?: list<string>, extra?: list<array{name: string, mime: string, data: string}>} $d
     *
     * @return array{string, array{rcpt: list<string>, bcc: list<string>, subject: string}, string} the last one is its Message-ID
     */
    private function pack(MailAccount $a, Member $by, array $d): array
    {
        $email = (new Email())
            ->from(new Address($a->getAddress(), $a->isShared() ? $by->getName().' · '.$a->getDisplayName() : $a->getDisplayName()))
            ->subject($d['subject']);
        self::checkSize($d['html'], $this->sizeOf($by, $d['attachments'] ?? []));
        self::body($email, $d['html']);
        foreach (['to', 'cc', 'bcc'] as $k) {
            foreach ($d[$k] as $addr) {
                $email->{'add'.ucfirst($k)}($addr instanceof Address ? $addr : Address::create($addr));
            }
        }
        $msgId = bin2hex(random_bytes(12)).'@'.substr((string) strrchr($a->getAddress(), '@'), 1);
        $email->getHeaders()->addIdHeader('Message-ID', $msgId);
        self::relate($email, $d['inReplyTo'] ?? '', $d['references'] ?? []);
        $this->attach($email, $by, $d['attachments'] ?? []);
        foreach ($d['extra'] ?? [] as $x) {
            $email->attach($x['data'], $x['name'], $x['mime']);
        }
        $plain = static fn (array $l): array => array_values(array_map(static fn (Address $x) => $x->getAddress(), $l));

        return [$email->toString(), ['rcpt' => $plain([...$email->getTo(), ...$email->getCc(), ...$email->getBcc()]), 'bcc' => $plain($email->getBcc()), 'subject' => $d['subject']], $msgId];
    }

    /**
     * @param list<string>          $rcpt
     * @param (\Closure(): void)|null $handingOver runs before the server can accept the mail
     *
     * @throws MaybeSent if the confirmation did not arrive after that
     */
    private function deliver(MailAccount $a, string $raw, array $rcpt, ?\Closure $handingOver = null): void
    {
        $sec = $a->getSmtpSecurity();
        $t = new SmtpTransport($this->guard->mailServer($a->getSmtpHost(), $a->getSmtpPort(), $sec, NetGuard::SMTP), $a->getSmtpPort(), 'ssl' === $sec, $a->getSmtpHost(), $handingOver ?? static function (): void {});
        // If the server does not offer STARTTLS, it ends here: never continue unencrypted without saying so
        $t->setAutoTls('none' !== $sec)->setRequireTls('none' !== $sec);
        $t->setUsername($a->getLogin())->setPassword($a->getPassword());
        // In pieces, otherwise the mail would be in memory several times
        $pieces = (static function () use ($raw): \Generator {
            for ($i = 0, $n = \strlen($raw); $i < $n; $i += 65536) {
                yield substr($raw, $i, 65536);
            }
        })();
        $t->send(new RawMessage($pieces), new Envelope(new Address($a->getAddress()), array_map(static fn (string $x) => new Address($x), $rcpt)));
    }

    /**
     * Files the sent mail in the mailbox (Gmail does this itself). If that fails, the mail has still been sent
     * and must not end up or stay in the outbox, or it would go out a second time.
     */
    private function fileSent(MailAccount $a, string $raw): void
    {
        if (str_contains($a->getSmtpHost(), 'gmail.com')) {
            return;
        }
        try {
            $sent = $this->special($a, 'se');
            if (null !== $sent) {
                $this->gateway($a)->append($a, $sent, $raw, true);
            }
        } catch (\Throwable) {
        }
    }

    private static function refusal(\Throwable $e): ?Refused
    {
        if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'net.') && 'net.unknown' !== $e->getMessage()) {
            return new Refused($e->getMessage());
        }
        // The compose window stays open. Whether it goes out again is up to the person, never the program.
        if ($e instanceof MaybeSent) {
            return new Refused('mail.maybe_sent');
        }
        $code = $e instanceof TransportException ? (int) $e->getCode() : 0;
        if ($code >= 530 && $code < 540) {
            return new Refused('mail.refused_login');
        }
        if (($code >= 500 && $code < 600) || $e instanceof \InvalidArgumentException) {
            return new Refused('mail.refused', mb_substr(trim((string) preg_replace('/^Expected response code .*? but got code "\d+", with message "(.*)"\.?$/s', '$1', Mime::clean($e->getMessage()))), 0, 200));
        }

        return null;
    }

    /**
     * Retries the outbox (from the cron job): a few per mailbox and only briefly, so that an undeliverable mail holds nobody up.
     * Before each step, the database records how far it got, so the next run does not repeat an aborted one:
     * the time to the next attempt always grows, what was handed over never goes out again, and what was given up stays given up.
     */
    public function retryOutbox(): int
    {
        $n = 0;
        $stop = microtime(true) + 8;
        $db = $this->em->getConnection();
        $tried = $down = [];
        $rows = $db->fetchAllAssociative('SELECT id, account_id, sender_id, tries, created_at, state, copied, envelope, error FROM mail_outbox WHERE next_try IS NULL OR next_try <= ? ORDER BY next_try, id', [(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        foreach ($rows as $o) {
            $box = (int) $o['account_id'];
            $account = $this->em->find(MailAccount::class, $box);
            if (microtime(true) > $stop) {
                break;
            }
            if (null === $account || isset($down[$box]) || ($tried[$box] = ($tried[$box] ?? 0) + 1) > 3) {
                continue;
            }
            $set = static function (array $x) use ($db, &$o): void {
                $db->update('mail_outbox', $x, ['id' => $o['id']]);
                $o = $x + $o;
            };
            $set(['next_try' => (new \DateTimeImmutable('+'.MailOutbox::pause((int) $o['tries']).' minutes'))->format('Y-m-d H:i:s'), 'tries' => $o['tries'] + 1]);
            /** @var array{rcpt: list<string>, bcc: list<string>, subject: string} $envelope */
            $envelope = json_decode(Crypto::decrypt((string) $o['envelope']), true);
            if (MailOutbox::WAITS === (int) $o['state']) {
                try {
                    $raw = $this->payload((int) $o['id']);
                    $this->deliver($account, $raw, $envelope['rcpt'], static fn () => $set(['state' => MailOutbox::MAYBE]));
                    // Remove first, then file: if the run aborts while filing, the mail is not sent again
                    $db->delete('mail_outbox', ['id' => $o['id']]);
                    $this->fileSent($account, $raw);
                    unset($raw);
                    ++$n;
                    continue;
                } catch (MaybeSent) {
                } catch (\Throwable $e) {
                    unset($raw);
                    $no = self::refusal($e);
                    $final = null !== $no && 'mail.refused' === $no->getMessage();
                    $old = new \DateTimeImmutable((string) $o['created_at']) < new \DateTimeImmutable('-2 days');
                    $set(['state' => $final || $old ? MailOutbox::FAILED : MailOutbox::WAITS, 'error' => mb_substr($no->why ?? '', 0, 200)]);
                    if (!$final) {
                        $down[$box] = true;
                    }
                    if (!$final && !$old) {
                        continue;
                    }
                }
            }
            if ($this->giveBack($account, $o, $envelope, $set) || new \DateTimeImmutable((string) $o['created_at']) < new \DateTimeImmutable('-14 days')) {
                $db->delete('mail_outbox', ['id' => $o['id']]);
            }
        }

        return $n;
    }

    private function payload(int $id): string
    {
        return Crypto::decrypt((string) $this->em->getConnection()->fetchOne('SELECT payload FROM mail_outbox WHERE id = ?', [$id]));
    }

    /**
     * The mail returns to the drafts, where it can be corrected and sent again, with a short notice in the inbox.
     *
     * @param array<string, mixed>                                            $o
     * @param array{rcpt: list<string>, bcc: list<string>, subject: string} $envelope
     * @param \Closure(array<string, mixed>): void                           $set
     *
     * @return bool false if the mailbox cannot be reached either: try again later
     */
    private function giveBack(MailAccount $a, array $o, array $envelope, \Closure $set): bool
    {
        $g = $this->gateway($a);
        try {
            $kept = 2 === (int) $o['copied'];
            if (0 === (int) $o['copied']) {
                $drafts = $this->special($a, 'dr');
                $set(['copied' => 1]);
                if (null !== $drafts) {
                    try {
                        $g->append($a, $drafts, ($envelope['bcc'] ? 'Bcc: '.implode(', ', $envelope['bcc'])."\r\n" : '').$this->payload((int) $o['id']), true);
                    } catch (\Throwable $e) {
                        $set(['copied' => 0]);
                        throw $e;
                    }
                    $set(['copied' => 2]);
                    $kept = true;
                }
            }
            $lang = $this->em->find(Member::class, (int) $o['sender_id'])?->getLanguage() ?? 'de';
            $say = fn (string $k, array $p = []): string => $this->t->trans('mail.'.$k, $p, null, $lang);
            $maybe = MailOutbox::MAYBE === (int) $o['state'];
            $text = array_filter([
                $say($maybe ? 'returned_maybe' : 'returned', ['%to%' => implode(', ', $envelope['rcpt'])]),
                '' !== (string) $o['error'] && !$maybe ? $say('returned_why', ['%why%' => (string) $o['error']]) : '',
                $say($kept ? 'returned_kept' : 'returned_lost'),
            ]);
            $email = (new Email())->from(new Address($a->getAddress(), $a->getDisplayName()))->to($a->getAddress())
                ->subject($say($maybe ? 'returned_maybe_subject' : 'returned_subject', ['%subject%' => $envelope['subject']]))->text(implode("\n\n", $text));
            $email->getHeaders()->addIdHeader('Message-ID', bin2hex(random_bytes(12)).'@'.substr((string) strrchr($a->getAddress(), '@'), 1));
            $g->append($a, 'INBOX', $email->toString(), false);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Keeps everything, even half-typed recipients. Anything a mail has no place for goes into a header of our own.
     *
     * @param array{to: list<string>, cc: list<string>, bcc: list<string>, subject: string, html: string, inReplyTo: string, references: list<string>, attachments: list<string>, mode: string, thread: string, uids: list<int>} $d
     */
    public function appendDraft(MailAccount $a, string $folder, Member $by, array $d): string
    {
        $email = (new Email())->from(new Address($a->getAddress(), $a->getDisplayName()))->subject($d['subject']);
        self::checkSize($d['html'], $this->sizeOf($by, $d['attachments']));
        self::body($email, $d['html']);
        $bcc = [];
        foreach (['to', 'cc', 'bcc'] as $k) {
            foreach ($d[$k] as $x) {
                try {
                    $addr = Address::create($x);
                } catch (\Throwable) {
                    continue;
                }
                'bcc' === $k ? $bcc[] = $addr : $email->{'add'.ucfirst($k)}($addr);
            }
        }
        $msgId = bin2hex(random_bytes(12)).'@'.substr((string) strrchr($a->getAddress(), '@'), 1);
        $email->getHeaders()->addIdHeader('Message-ID', $msgId);
        self::relate($email, $d['inReplyTo'], $d['references']);
        $this->attach($email, $by, $d['attachments']);
        $keep = array_intersect_key($d, array_flip(['to', 'cc', 'bcc', 'mode', 'thread', 'uids', 'inReplyTo', 'references']));
        $email->getHeaders()->addTextHeader(self::DRAFT, implode(' ', str_split(base64_encode((string) json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 70)));
        // Symfony omits blind copies when writing so they never reach recipients. A draft needs them, also for other programs.
        $raw = ($bcc ? (new \Symfony\Component\Mime\Header\MailboxListHeader('Bcc', $bcc))->toString()."\r\n" : '').$email->toString();
        $this->gateway($a)->append($a, $folder, $raw, true);

        return $msgId;
    }

    /**
     * If the draft comes from another program, the usual headers apply.
     *
     * @param array<string, mixed> $m
     *
     * @return array{to: list<string>, cc: list<string>, bcc: list<string>, mode: string, thread: string, uids: list<int>, inReplyTo: string, references: list<string>}
     */
    public static function draftOf(array $m): array
    {
        $x = json_decode((string) base64_decode((string) preg_replace('/\s+/', '', (string) $m['draft'])), true);
        $x = \is_array($x) ? $x : [];
        $texts = static fn (mixed $v) => array_values(array_filter(\is_array($v) ? $v : [], \is_string(...)));
        $lines = static fn (array $l) => array_map(static fn (array $y) => (new Address($y['addr'], $y['name']))->toString(), array_values(array_filter($l, static fn (array $y) => false !== filter_var($y['addr'], FILTER_VALIDATE_EMAIL))));
        $text = static fn (string $k) => \is_string($x[$k] ?? null) ? $x[$k] : '';

        return [
            'to' => isset($x['to']) ? $texts($x['to']) : $lines($m['to']), 'cc' => isset($x['cc']) ? $texts($x['cc']) : $lines($m['cc']), 'bcc' => isset($x['bcc']) ? $texts($x['bcc']) : $lines($m['bcc']),
            'mode' => \in_array($text('mode'), ['reply', 'replyall', 'forward'], true) ? $text('mode') : ('' !== $m['inReplyTo'] ? 'reply' : 'new'),
            'thread' => preg_match('/^[a-f0-9]{32}$/', $text('thread')) ? $text('thread') : '',
            'uids' => array_values(array_filter(\is_array($x['uids'] ?? null) ? $x['uids'] : [], \is_int(...))),
            'inReplyTo' => $text('inReplyTo') ?: $m['inReplyTo'], 'references' => isset($x['references']) ? $texts($x['references']) : $m['references'],
        ];
    }

    /** Path of the folder with a special role (in, dr, se, ar, sp, tr) */
    public function special(MailAccount $a, string $role): ?string
    {
        foreach ($this->gateway($a)->folders($a) as $f) {
            if ($f['special'] === $role) {
                return $f['path'];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null as in the list, plus folder
     */
    public function find(MailAccount $a, string $id): ?array
    {
        $g = $this->gateway($a);
        $order = ['in' => 0, 'ar' => 1, '' => 2, 'se' => 3, 'sp' => 4, 'tr' => 5];
        $folders = array_values(array_filter($g->folders($a), static fn (array $f) => 'dr' !== $f['special']));
        usort($folders, static fn (array $x, array $y) => ($order[$x['special']] ?? 2) <=> ($order[$y['special']] ?? 2));
        foreach ($folders as $f) {
            $m = $g->findById($a, $f['path'], $id);
            if (null === $m) {
                continue;
            }
            foreach (Threads::group($g->findBySubject($a, $f['path'], Threads::normSubject((string) $m['subject']))) as $t) {
                if (\in_array($m['uid'], $t['uids'], true)) {
                    return $t + ['folder' => $f['path']];
                }
            }

            return Threads::group([$m])[0] + ['folder' => $f['path']];
        }

        return null;
    }

    public function archive(MailAccount $a): string
    {
        $path = $this->special($a, 'ar');
        if (null === $path) {
            $path = $this->gateway($a)->child($a, '', 'Archive');
            $this->gateway($a)->createFolder($a, $path);
        }

        return $path;
    }


    /**
     * Uploads stay here only until the mail is sent, otherwise for one day.
     *
     * @param bool $reuse if the same file is already there, it is used again: when forwarding, every opening fetches the same attachments
     *
     * @throws Full
     *
     * @return array{id: string, name: string, size: int}
     */
    public function storeUpload(Member $m, string $data, string $name, string $mime, bool $reuse = false): array
    {
        $dir = $this->state->uploadDir().'/'.$m->getId();
        $name = mb_substr(Mime::clean($name), 0, 200);
        $size = \strlen($data);
        if ($size > self::MAX_FILE) {
            throw new Full('mail.too_big');
        }
        $hash = hash('sha256', $name.'|'.$mime.'|'.$data);

        $again = static function () use ($dir, $name, $size, $hash): ?array {
            foreach (self::uploads($dir) as $id => $f) {
                if ($hash === ($f['hash'] ?? '')) {
                    self::note($dir.'/'.$id, ['uses' => (int) ($f['uses'] ?? 1) + 1] + $f);

                    return ['id' => (string) $id, 'name' => $name, 'size' => $size];
                }
            }

            return null;
        };

        return $this->quota->store('mail-'.$m->getId(), $size, static fn () => array_map(static fn (array $f) => (int) $f['size'], array_values(self::uploads($dir))), self::MAX_UPLOADS, 100, 'mail.uploads_full', function () use ($dir, $data, $name, $mime, $size, $hash): array {
            Files::dir($dir);
            $id = bin2hex(random_bytes(12));
            if (false === @file_put_contents($dir.'/'.$id, Crypto::encrypt($data))) {
                @unlink($dir.'/'.$id);
                throw new Full('api.no_space');
            }
            self::note($dir.'/'.$id, ['name' => $name, 'mime' => $mime, 'size' => $size, 'hash' => $hash, 'uses' => 1]);

            return ['id' => $id, 'name' => $name, 'size' => $size];
        }, $reuse ? $again : null);
    }

    /** @return array<string, array<string, mixed>> ID => details */
    private static function uploads(string $dir): array
    {
        $out = [];
        foreach (glob($dir.'/*.json') ?: [] as $f) {
            $x = json_decode((string) @file_get_contents($f), true);
            $out[basename($f, '.json')] = (\is_array($x) ? $x : []) + ['size' => 0];
        }

        return $out;
    }

    /** @param array<string, mixed> $x details stored next to the file; writing them makes both count as fresh again */
    private static function note(string $file, array $x): void
    {
        file_put_contents($file.'.json', json_encode($x, \JSON_INVALID_UTF8_SUBSTITUTE));
        @touch($file);
    }

    /**
     * @param list<string> $ids
     * @param bool         $soon delete only after ten minutes, because discarding can be undone
     */
    public function release(Member $m, array $ids, bool $soon): void
    {
        foreach (array_unique($ids) as $id) {
            $f = $this->state->uploadDir().'/'.$m->getId().'/'.$id;
            $x = preg_match('/^[a-f0-9]{24}$/', $id) ? json_decode((string) @file_get_contents($f.'.json'), true) : null;
            if (!\is_array($x)) {
                continue;
            }
            if (($x['uses'] ?? 1) > 1) {
                self::note($f, ['uses' => $x['uses'] - 1] + $x);
            } elseif ($soon) {
                // The cron job removes anything one day old
                @touch($f, time() - 86400 + 600);
                @touch($f.'.json', time() - 86400 + 600);
            } else {
                @unlink($f);
                @unlink($f.'.json');
            }
        }
    }

    /** @return array{data: string, name: string, mime: string}|null */
    private function upload(Member $m, string $id): ?array
    {
        $f = $this->state->uploadDir().'/'.$m->getId().'/'.$id;
        if (!preg_match('/^[a-f0-9]{24}$/', $id) || !is_file($f)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($f.'.json'), true);
        @touch($f);
        @touch($f.'.json');

        return ['data' => Crypto::decrypt((string) file_get_contents($f)), 'name' => (string) $meta['name'], 'mime' => (string) $meta['mime']];
    }

    public static function text(string $html): string
    {
        $t = (string) preg_replace(['/<br\s*\/?>/i', '/<\/p>/i', '/<\/div>/i'], "\n", $html);

        return trim(html_entity_decode(strip_tags($t)));
    }
}
