<?php

declare(strict_types=1);

namespace App\Controller;

use App\Calendar\GuestInvites;
use App\Entity\EventGuest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** For guests outside the workspace. Saved only after a click on the page, not when the link is merely opened. */
final class GuestController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites, private readonly \App\Service\Address $address, private readonly \Symfony\Contracts\Translation\TranslatorInterface $t) {}

    #[Route('/reply/{token}', name: 'guest_answer', requirements: ['token' => '[a-f0-9]{32}'], methods: ['GET', 'POST'])]
    public function answer(string $token, Request $r): Response
    {
        $g = $this->em->getRepository(EventGuest::class)->findOneBy(['tokenHash' => EventGuest::hash($token)]);
        if (null === $g || null !== $g->getEvent()->getCancelledAt()) {
            return $this->render('guest/answer.html.twig', ['gone' => true, 'booking' => $g?->getEvent()->isBooked() ?? false], new Response('', 410));
        }
        $ev = $g->getEvent();
        $saved = false;
        // The link itself is the credential: whoever does not know it cannot trick anyone into submitting it either
        if ($r->isMethod('POST')) {
            $was = $g->getStatus();
            $g->respond((string) $r->request->get('status'));
            if ($was !== $g->getStatus()) {
                $this->invites->declinedBooking($ev, $g, $this->address->url($r));
            }
            $this->em->flush();
            $saved = true;
        }
        $pick = (string) $r->query->get('s', $g->getStatus());

        return $this->render('guest/answer.html.twig', [
            'gone' => false, 'saved' => $saved, 'pick' => \in_array($pick, ['yes', 'maybe', 'no'], true) ? $pick : '',
            'title' => $this->invites->title($ev, $g, false), 'when' => $this->invites->when($ev), 'location' => $ev->getLocation(),
            'booking' => $ev->isBooked(), 'start' => $ev->getStartsAt(),
            'kind' => preg_match('#^https?://#i', $ev->getLocation()) || $ev->getLocation() === $this->t->trans('booking.event_video', [], null, $ev->getOwner()->getLanguage()) ? 'video' : (null !== $ev->getBookingLink() && $ev->getLocation() !== $ev->getBookingLink()->getAddress() ? 'phone' : 'place'),
            'host' => $ev->getOwner()->getName(), 'status' => $g->getStatus(),
        ]);
    }
}
