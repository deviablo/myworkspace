<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventGuest;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Whoever books decides where the confirmation goes. Limits per link and per recipient keep booking links from being used
 * to flood other people's mailboxes. The limit per visitor address is only an extra, as everyone looks the same behind a proxy.
 */
final class BookingLimits
{
    /** Open appointments one address can have through the same link */
    private const OPEN = 2;

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'limiter.booking')] private readonly RateLimiterFactory $visitor,
        #[Autowire(service: 'limiter.booking_proxy')] private readonly RateLimiterFactory $proxy,
        #[Autowire(service: 'limiter.booking_hour')] private readonly RateLimiterFactory $hour,
        #[Autowire(service: 'limiter.booking_day')] private readonly RateLimiterFactory $day,
        #[Autowire(service: 'limiter.booking_recipient')] private readonly RateLimiterFactory $recipient,
    ) {}

    public function visitor(Request $r): bool
    {
        $ip = (string) $r->getClientIp();
        // Behind a proxy the workspace does not know, all customers seem to share one address and need more room.
        // There still has to be a limit, because anyone can send this header.
        $many = (!$r->isFromTrustedProxy() && ($r->headers->has('X-Forwarded-For') || $r->headers->has('Forwarded'))) || IpUtils::isPrivateIp($ip);

        return ($many ? $this->proxy : $this->visitor)->create(self::network($ip))->consume()->isAccepted();
    }

    /** With IPv6 every connection has a whole network (/64) of addresses */
    private static function network(string $ip): string
    {
        $b = str_contains($ip, ':') ? @inet_pton($ip) : false;

        return false === $b ? $ip : bin2hex(substr($b, 0, 8));
    }

    /** Checks first, then counts, and only actual bookings. Runs inside the lock per person. */
    public function book(BookingLink $l, string $email): ?string
    {
        // Everything after "+" ends up in the same mailbox
        $to = hash('sha256', (string) preg_replace('/\+[^@]*(?=@)/', '', mb_strtolower(trim($email))));
        $all = [$this->recipient->create($to), $this->hour->create((string) $l->getId()), $this->day->create((string) $l->getId())];
        if ($all[0]->consume(0)->getRemainingTokens() < 1 || $this->open($l, $email) >= self::OPEN) {
            return 'booking.enough';
        }
        foreach ($all as $x) {
            if ($x->consume(0)->getRemainingTokens() < 1) {
                return 'booking.throttled';
            }
        }
        foreach ($all as $x) {
            $x->consume();
        }

        return null;
    }

    private function open(BookingLink $l, string $email): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(g.id) FROM '.EventGuest::class.' g JOIN '.Event::class.' e WITH g.event = e WHERE e.bookingLink = :l AND g.email = :m AND e.cancelledAt IS NULL AND e.endsAt > :now')
            ->setParameters(['l' => $l, 'm' => mb_strtolower(trim($email)), 'now' => Clock::now()])->getSingleScalarResult();
    }

    /** No addresses or links in names: the name appears in the mail to the recipient */
    public static function isName(string $s): bool
    {
        // "Prof.De Jong" is a name, "gewinn.de" is not: endings that also occur in names only count at the end
        return !preg_match('~[<>@]|//|\bwww\.|[\w-]{2,}\.(?:(?:com|net|org|info|biz|xyz|top|shop|online|site|store|link|click|live|club|vip|app|dev|io|ru|cn)\b|(?:de|at|ch|eu|co|me|cc|nl|fr|it|es|pl)(?:$|[/?:]))~iu', trim($s));
    }
}
