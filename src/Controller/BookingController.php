<?php

declare(strict_types=1);

namespace App\Controller;

use App\Calendar\Booking;
use App\Calendar\BookingLimits;
use App\Calendar\GuestInvites;
use App\Entity\BookingLink;
use App\Language\Format;
use App\Security\Stamp;
use App\Service\Avatars;
use App\Tasks\Clock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Only free times are shown, nothing from the calendar itself. */
final class BookingController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Booking $booking,
        private readonly Avatars $avatars,
        private readonly \App\Service\Address $address,
        private readonly Format $format,
        private readonly BookingLimits $limits,
        private readonly Stamp $stamp,
        private readonly GuestInvites $invites,
    ) {}

    #[Route('/book/{token}', name: 'booking', requirements: ['token' => '[a-f0-9]{24}'], methods: ['GET', 'POST'])]
    public function page(string $token, Request $r): Response
    {
        $l = $this->link($token);
        if (null === $l) {
            return $this->render('guest/booking.html.twig', ['gone' => true], new Response('', 410));
        }
        $slots = $this->booking->offered($l);
        $day = (string) $r->query->get('day', '');
        $time = (string) $r->query->get('time', '');
        if (!isset($slots[$day])) {
            $day = (string) (array_key_first($slots) ?? '');
            $time = '';
        }
        if (!\in_array($time, $slots[$day] ?? [], true)) {
            $time = '';
        }
        $error = null;
        if ($r->isMethod('POST') && '' === $time) {
            $error = 'booking.taken';
        }
        // No on-site appointments on days working from home
        $kinds = '' !== $day ? $this->booking->kinds($l, new \DateTimeImmutable($day)) : $l->getKinds();
        $form = ['first' => '', 'last' => '', 'email' => '', 'phone' => '', 'message' => '', 'kind' => 1 === \count($kinds) ? $kinds[0] : ''];
        if ($r->isMethod('POST') && '' !== $time) {
            foreach ($form as $k => $_) {
                $v = trim((string) $r->request->get($k, ''));
                $form[$k] = 'message' === $k ? mb_substr($v, 0, 2000) : (string) preg_replace('/\s+/u', ' ', $v);
            }
            if (!$this->stamp->ok(self::form($token, $day, $time), (string) $r->request->get('_token', ''))) {
                $error = 'booking.expired';
            } elseif ('' !== (string) $r->request->get('website', '')) {
                $error = 'booking.refused';
            } elseif (!$this->limits->visitor($r)) {
                $error = 'booking.throttled';
            } elseif (!\in_array($form['kind'], $kinds, true)) {
                $error = 'booking.pick_kind';
            } elseif ('' === $form['first'] || '' === $form['last'] || \strlen($form['email']) > 200 || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
                $error = 'booking.who_missing';
            } elseif (!BookingLimits::isName($form['first']) || !BookingLimits::isName($form['last'])) {
                $error = 'booking.bad_name';
            } elseif (('phone' === $form['kind'] || '' !== $form['phone']) && !preg_match('/^\+?[\d\s\/()-]{6,40}$/', $form['phone'])) {
                $error = 'booking.phone_missing';
            } else {
                $form['first'] = mb_substr($form['first'], 0, 60);
                $form['last'] = mb_substr($form['last'], 0, 60);
                $res = $this->booking->book($l, $day, $time, $form, $this->address->url($r), $r->getLocale());
                if (\is_string($res)) {
                    $error = $res;
                    $slots = $this->booking->slots($l);
                    if (!\in_array($time, $slots[$day] ?? [], true)) {
                        $time = '';
                    }
                } else {
                    [$ev, $mailed] = $res;

                    return $this->render('guest/booking.html.twig', $this->base($l, $kinds) + [
                        'gone' => false, 'done' => true, 'mailed' => $mailed, 'email' => $form['email'], 'kind' => $form['kind'], 'start' => $ev->getStartsAt(),
                        'ics' => $this->invites->ics($ev, null, 'PUBLISH', $this->invites->guests($ev)[0] ?? null),
                        'when' => $this->format->day($ev->getStartsAt()), 'span' => Format::span($ev->getStart(), $ev->getMinutes()),
                        'how' => $this->booking->howHtml($l, $form['kind'], $form['phone'], $r->getLocale()),
                    ]);
                }
            }
        }
        $now = Clock::today();
        $last = $slots ? new \DateTimeImmutable((string) array_key_last($slots)) : $now;
        // Whole weeks before the first free day would only be grey numbers
        $first = max($now, new \DateTimeImmutable((string) (array_key_first($slots) ?? 'today')));
        $days = [];
        for ($d = $first->modify('monday this week'); $d <= $last->modify('sunday this week'); $d = $d->modify('+1 day')) {
            if ((int) $d->format('N') < 6) {
                $k = $d->format('Y-m-d');
                $days[] = ['key' => $k, 'n' => $d->format('j'), 'long' => $this->format->day($d), 'free' => isset($slots[$k])];
            }
        }

        return $this->render('guest/booking.html.twig', $this->base($l, $kinds) + [
            'gone' => false, 'done' => false, 'days' => $days, 'day' => $day, 'time' => $time, 'times' => array_map(static fn (string $t) => ['key' => $t, 'label' => Format::clock(Booking::minutes($t))], $slots[$day] ?? []),
            'months' => $slots ? $this->format->months(new \DateTimeImmutable((string) array_key_first($slots)), $last) : '',
            'dayLabel' => '' !== $day ? $this->format->day(new \DateTimeImmutable($day)) : '',
            'span' => '' !== $time ? Format::span(Booking::minutes($time), $l->getDuration()) : '',
            'error' => $error, 'form' => $form, 'stamp' => $this->stamp->make(self::form($token, $day, $time)),
        ]);
    }

    #[Route('/book/{token}/photo', name: 'booking_avatar', requirements: ['token' => '[a-f0-9]{24}'], methods: ['GET'])]
    public function avatar(string $token): Response
    {
        $m = $this->em->getRepository(BookingLink::class)->findOneBy(['token' => $token])?->getOwner();
        if (null === $m || null === $m->getAvatar() || !is_file($this->avatars->path($m))) {
            throw $this->createNotFoundException();
        }
        $res = new BinaryFileResponse($this->avatars->path($m), 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
        $res->setPrivate();
        $res->setMaxAge(3600);

        return $res;
    }

    private static function form(string $token, string $day, string $time): string { return 'booking|'.$token.'|'.$day.'|'.$time; }

    private function link(string $token): ?BookingLink
    {
        return $this->em->getRepository(BookingLink::class)->findOneBy(['token' => $token]);
    }

    /**
     * @param list<string> $kinds
     *
     * @return array<string, mixed>
     */
    private function base(BookingLink $l, array $kinds): array
    {
        $m = $l->getOwner();

        return [
            'token' => $l->getToken(), 'title' => $l->getTitle(),
            'kinds' => array_map(static fn (string $k) => ['k' => $k, 'label' => 'booking.'.$k], $kinds),
            'duration' => $this->format->duration($l->getDuration()), 'place' => \in_array('place', $kinds, true) ? $l->getAddress() : '',
            'host' => $m->getName(), 'initial' => mb_strtoupper(mb_substr($m->getName(), 0, 1)), 'color' => $m->getColor(),
            'photo' => null !== $m->getAvatar() ? $m->getAvatar() : null,
        ];
    }

}
