<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Member;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;
use Doctrine\ORM\EntityManagerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;
use Sabre\VObject\Settings;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Fetched by the server, never by the browser; internal addresses are blocked. */
final class Subscriptions
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_EVENTS = 5000;
    public const REFRESH_MINUTES = 30;
    private const MAX_ENTRIES = 2000;
    /** The only properties needed. Attendees, descriptions and Outlook extras usually make up most of the file. */
    private const KEEP = 'BEGIN|END|VERSION|X-WR-CALNAME|UID|DTSTART|DTEND|DURATION|SUMMARY|LOCATION|RRULE|RDATE|EXDATE|RECURRENCE-ID|TZID|TZOFFSETFROM|TZOFFSETTO|TZNAME|X-LIC-LOCATION|X-MICROSOFT-CDO-TZID';
    public const CUT = 'subscription.cut';
    private const SECONDS = 5;

    public function __construct(private readonly EntityManagerInterface $em, private readonly HttpClientInterface $http) {}

    public static function normalize(string $url): string
    {
        $url = trim($url);
        $url = (string) preg_replace('#^webcals?://#i', 'https://', $url);
        if (preg_match('#^https://(www\.)?dropbox\.com/#i', $url)) {
            $url = (string) preg_replace('/([?&])dl=0/', '$1dl=1', $url);
            if (!str_contains($url, 'dl=1')) {
                $url .= (str_contains($url, '?') ? '&' : '?').'dl=1';
            }
        }

        return $url;
    }

    /** @return array{name: string, events: list<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}>, cut: bool, etag: string, notModified: bool} */
    public function fetch(string $url, string $etag = ''): array
    {
        $url = self::normalize($url);
        for ($hop = 0; $hop < 4; ++$hop) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = (string) ($parts['host'] ?? '');
            if (!\in_array($scheme, ['http', 'https'], true) || '' === $host || !\in_array($parts['port'] ?? 443, [80, 443], true)) {
                throw new \RuntimeException('subscription.bad_link');
            }
            $ip = $this->publicIp($host);
            $res = $this->http->request('GET', $url, [
                'timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0, 'resolve' => [$host => $ip],
                'headers' => array_filter(['Accept' => 'text/calendar, */*', 'If-None-Match' => $etag ?: null]),
            ]);
            $code = $res->getStatusCode();
            if ($code >= 300 && $code < 400 && 304 !== $code) {
                $loc = $res->getHeaders(false)['location'][0] ?? '';
                $url = str_starts_with($loc, '/') ? $scheme.'://'.$host.$loc : $loc;
                continue;
            }
            if (304 === $code) {
                return ['name' => '', 'events' => [], 'cut' => false, 'etag' => $etag, 'notModified' => true];
            }
            if ($code >= 400) {
                throw new \RuntimeException('subscription.unreachable');
            }
            $body = '';
            foreach ($this->http->stream($res) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $res->cancel();
                    throw new \RuntimeException('subscription.too_big');
                }
            }

            return $this->parse($body) + ['etag' => (string) ($res->getHeaders(false)['etag'][0] ?? ''), 'notModified' => false];
        }
        throw new \RuntimeException('subscription.redirects');
    }

    private function publicIp(string $host): string
    {
        try {
            return \App\Security\NetGuard::publicIp($host);
        } catch (\RuntimeException) {
            throw new \RuntimeException('subscription.internal');
        }
    }

    /**
     * Expands series from one year back to two years ahead.
     *
     * @return array{name: string, events: list<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}>, cut: bool} cut: there were too many, the rest is missing
     */
    public function parse(string $ics): array
    {
        $ics = (string) preg_replace(["/\r\n?/", "/\n[ \t]/", '/^(?!(?:'.self::KEEP.')[:;]).*+\n?/im', '/^BEGIN:VALARM\n(?:(?!BEGIN:|END:).*+\n)*+END:VALARM\n/im'], ["\n", '', '', ''], $ics);
        // Rough estimate of the memory each line and property costs when parsing
        if (600 * substr_count($ics, "\n") + 1200 * substr_count($ics, ';') > intdiv(\App\Mail\RawMail::room(), 2) || substr_count(strtoupper($ics), 'BEGIN:VEVENT') > self::MAX_ENTRIES) {
            throw new \RuntimeException('subscription.too_big');
        }
        try {
            $cal = Reader::read($ics, Reader::OPTION_FORGIVING);
        } catch (\Throwable) {
            throw new \RuntimeException('subscription.no_calendar');
        }
        if (!$cal instanceof VCalendar) {
            throw new \RuntimeException('subscription.no_calendar');
        }
        $name = \App\Mail\Mime::clean((string) ($cal->{'X-WR-CALNAME'} ?? ''));
        // A series belongs together with its individually changed occurrences, recognisable by the UID
        $groups = [];
        foreach ($cal->select('VEVENT') as $ev) {
            if (!$ev instanceof VEvent || !isset($ev->DTSTART)) {
                continue;
            }
            // Everything else would be copied with every repetition
            foreach ($ev->children() as $c) {
                if (!\in_array($c->name, ['UID', 'DTSTART', 'DTEND', 'DURATION', 'SUMMARY', 'LOCATION', 'RRULE', 'RDATE', 'EXDATE', 'RECURRENCE-ID'], true)) {
                    $ev->remove($c);
                }
            }
            $series = isset($ev->RRULE) || isset($ev->RDATE) || isset($ev->{'RECURRENCE-ID'});
            $uid = (string) ($ev->UID ?? '');
            $groups[$series && '' !== $uid ? 'u'.$uid : \count($groups)][] = $ev;
        }
        $out = [];
        $cut = false;
        $stop = microtime(true) + self::SECONDS;
        foreach ($groups as $evs) {
            try {
                foreach ($this->occurrences($evs) as $row) {
                    if (\count($out) >= self::MAX_EVENTS || microtime(true) > $stop) {
                        $cut = true;
                        break 2;
                    }
                    $out[] = $row;
                }
            } catch (\Throwable) {
                // Only this entry is unusable, not the others
            }
        }

        return ['name' => $name, 'events' => $out, 'cut' => $cut];
    }

    /**
     * Yielded one by one so that the limits apply immediately.
     *
     * @param non-empty-list<VEvent> $evs
     *
     * @return iterable<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}>
     */
    private function occurrences(array $evs): iterable
    {
        $from = new \DateTimeImmutable('-1 year');
        $to = new \DateTimeImmutable('+2 years');
        foreach ($evs as $ev) {
            if (isset($ev->RRULE) && !self::sensible((string) $ev->RRULE)) {
                unset($ev->RRULE);
            }
        }
        if (1 === \count($evs) && !isset($evs[0]->RRULE) && !isset($evs[0]->RDATE)) {
            $row = self::row($evs[0]);
            if (null !== $row && $row['end'] >= $from && $row['start'] < $to) {
                yield $row;
            }

            return;
        }
        Settings::$maxRecurrences = 20000;
        $it = new EventIterator($evs, null, new \DateTimeZone(date_default_timezone_get()));
        for ($it->fastForward($from); $it->valid() && $it->getDtStart() < $to; $it->next()) {
            $row = self::row($it->getEventObject());
            if (null !== $row) {
                yield $row;
            }
        }
    }

    /** Whether the entry repeats at most daily. Anything denser is useless in a calendar, and impossible hours make the library loop forever. */
    private static function sensible(string $rule): bool
    {
        return 1 === preg_match('/(?:^|;)FREQ=(DAILY|WEEKLY|MONTHLY|YEARLY)(?:;|$)/i', $rule) && !preg_match('/BY(?:HOUR|MINUTE|SECOND)=/i', $rule);
    }

    /** @return array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}|null null = outside any sensible period */
    private static function row(VEvent $ev): ?array
    {
        if (!isset($ev->DTSTART)) {
            return null;
        }
        $tz = new \DateTimeZone(date_default_timezone_get());
        $allDay = !$ev->DTSTART->hasTime();
        $start = \DateTimeImmutable::createFromInterface($ev->DTSTART->getDateTime($tz))->setTimezone($tz);
        if (isset($ev->DTEND)) {
            $end = \DateTimeImmutable::createFromInterface($ev->DTEND->getDateTime($tz))->setTimezone($tz);
        } elseif (isset($ev->DURATION)) {
            $end = $start->add($ev->DURATION->getDateInterval());
        } else {
            $end = $allDay ? $start->modify('+1 day') : $start;
        }
        if ($allDay) {
            // The iCalendar end is exclusive; in the workspace an all-day entry ends on its last day
            $start = $start->setTime(0, 0);
            $end = $end->setTime(0, 0)->modify('-1 day');
        }
        $end = max($start, $end);
        if ((int) $start->format('Y') < 1970 || (int) $end->format('Y') >= 2100) {
            return null;
        }

        return ['title' => \App\Mail\Mime::clean((string) ($ev->SUMMARY ?? '')), 'location' => \App\Mail\Mime::clean((string) ($ev->LOCATION ?? '')), 'start' => $start, 'end' => $end, 'allDay' => $allDay];
    }

    public function refresh(Subscription $s): void
    {
        // Record first, then fetch: if the run dies on this calendar, the others get their turn next time
        $s->begin();
        $this->em->flush();
        try {
            $r = $this->fetch($s->getUrl(), $s->getEtag());
            if (!$r['notModified']) {
                $this->store($s, $r['events']);
            }
            $s->fetched($r['etag'], $r['notModified'] ? $s->getError() === self::CUT : $r['cut']);
        } catch (\Throwable $e) {
            $s->failed(self::reason($e));
        }
        $this->em->flush();
    }

    /** What the person may read. Connection errors contain addresses and ports that could be used to explore the server's network. */
    public static function reason(\Throwable $e): string
    {
        return str_starts_with($e->getMessage(), 'subscription.') ? $e->getMessage() : 'subscription.failed';
    }

    /** @param list<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}> $events */
    public function store(Subscription $s, array $events): void
    {
        $this->em->wrapInTransaction(function () use ($s, $events): void {
            $this->em->createQuery('DELETE FROM '.SubscriptionEvent::class.' e WHERE e.subscription = :s')->setParameter('s', $s)->execute();
            foreach ($events as $e) {
                $this->em->persist(new SubscriptionEvent($s, $e['title'], $e['location'], $e['start'], $e['end'], $e['allDay']));
            }
        });
    }

    public function refreshDue(?Member $m = null, int $max = 3, ?float $until = null): int
    {
        $qb = $this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's')
            ->where('s.nextFetch IS NULL OR s.nextFetch <= :now')->setParameter('now', new \DateTimeImmutable())
            ->orderBy('s.nextFetch', 'ASC')->setMaxResults($max);
        if (null !== $m) {
            $qb->andWhere('s.member = :m')->setParameter('m', $m);
        }
        $n = 0;
        foreach ($qb->getQuery()->getResult() as $s) {
            if (null !== $until && microtime(true) > $until) {
                break;
            }
            $this->refresh($s);
            ++$n;
        }

        return $n;
    }
}
