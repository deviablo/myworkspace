<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Recurrence;
use App\Calendar\Workdays;
use App\Contacts\ContactService;
use App\Entity\Contact;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\MailAccount;
use App\Mail\MailService;
use App\Mail\Threads;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Address books. "account" is the mailbox being looked from: for an own one (or none) it is the personal book,
 * for a shared one that mailbox's book.
 */
#[Route('/api/contacts')]
final class ContactController extends ApiBase
{
    private const BUDGET = 6;

    public function __construct(private readonly EntityManagerInterface $em, private readonly ContactService $contacts, private readonly MailService $mail) {}

    #[Route('', methods: ['GET'])]
    public function list(Request $r): JsonResponse
    {
        return $this->json_($this->contacts->all($this->me(), $this->box($r->query->get('account'))));
    }

    #[Route('/all', methods: ['GET'])]
    public function everywhere(): JsonResponse
    {
        return $this->json_($this->contacts->everywhere($this->me()));
    }

    #[Route('/find', methods: ['GET'])]
    public function find(Request $r): JsonResponse
    {
        return new JsonResponse(['contact' => $this->contacts->find($this->me(), $this->box($r->query->get('account')), self::str($r->query->get('address')))?->json()]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        $box = $this->box($b['account'] ?? null);
        if (null !== ($e = self::check($b, true))) {
            return $this->fail($e);
        }
        $c = $this->contacts->find($me, $box, self::str($b['address']), true);
        if (null !== $c && !$c->isDeleted()) {
            return $this->fail('contact.exists', 409);
        }
        $c ??= $this->contacts->make($me, $box, self::str($b['address']), '');
        $c->setDeleted(false);
        foreach (array_keys(Contact::FIELDS) as $f) {
            $c->set($f, self::str($b[$f] ?? ''));
        }
        $this->em->persist($c);
        $this->em->flush();

        return new JsonResponse($c->json());
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d{1,18}'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $c = $this->contact($id);
        $b = $this->body($r);
        if (null !== ($e = self::check($b, false))) {
            return $this->fail($e);
        }
        if (isset($b['address']) && mb_strtolower(trim(self::str($b['address']))) !== $c->getAddress()) {
            $there = $this->contacts->find($this->me(), $c->getAccount(), self::str($b['address']), true);
            if (null !== $there && !$there->isDeleted()) {
                return $this->fail('contact.exists', 409);
            }
            if (null !== $there) {
                $this->em->remove($there);
            }
            $c->setAddress(self::str($b['address']));
        }
        foreach (array_keys(Contact::FIELDS) as $f) {
            if (isset($b[$f])) {
                $c->set($f, self::str($b[$f]));
            }
        }
        $this->em->flush();

        return new JsonResponse($c->json());
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function remove(int $id): JsonResponse
    {
        $this->contact($id)->setDeleted(true);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{id}/restore', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function restore(int $id): JsonResponse
    {
        $this->contact($id, true)->setDeleted(false);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Only events I can see and mailboxes I have access to; without spam, bin and drafts. */
    #[Route('/history', methods: ['GET'])]
    public function history(Request $r): JsonResponse
    {
        $addr = mb_strtolower(trim(self::str($r->query->get('address'))));
        if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            return new JsonResponse(['mails' => [], 'events' => []]);
        }
        $events = $this->events($addr);
        // Releases the session lock: other requests of the same person must not wait for slow mail servers
        $r->getSession()->save();
        $mails = [];
        $start = microtime(true);
        foreach ($this->mail->accounts($this->me()) as $a) {
            $g = $this->mail->gateway($a);
            try {
                $folders = array_filter($g->folders($a), static fn (array $f) => \in_array($f['special'], ['in', 'se', 'ar', ''], true));
            } catch (\Throwable) {
                continue;
            }
            foreach ($folders as $f) {
                if (microtime(true) - $start > self::BUDGET) {
                    break 2;
                }
                try {
                    $found = $g->list($a, $f['path'], 1, 10, 'all', $addr)['items'];
                } catch (\Throwable) {
                    continue;
                }
                foreach (Threads::group($found) as $t) {
                    if ($t['fromAddr'] === $addr || \in_array($addr, array_column([...$t['to'], ...$t['cc']], 'addr'), true)) {
                        $k = $a->getId().'|'.$t['thread'];
                        if (!isset($mails[$k]) || $mails[$k]['date'] < $t['date']) {
                            $mails[$k] = $t + ['acct' => $a->getId(), 'folder' => $f['path']];
                        }
                    }
                }
            }
        }
        usort($mails, static fn (array $x, array $y) => strcmp($y['date'], $x['date']));

        return new JsonResponse(['mails' => \array_slice($mails, 0, 20), 'events' => $events]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(string $addr): array
    {
        $me = $this->me();
        $rows = $this->em->createQuery('SELECT e FROM '.Event::class.' e JOIN '.EventGuest::class.' g WITH g.event = e WHERE g.email = :addr AND e.cancelledAt IS NULL AND (e.owner = :me OR EXISTS(SELECT 1 FROM '.EventAttendee::class.' a WHERE a.event = e AND a.member = :me)) AND (e.endsAt >= :from OR e.recurrence <> :none) ORDER BY e.startsAt DESC')
            ->setParameters(['me' => $me, 'addr' => $addr, 'from' => new \DateTimeImmutable('-1 year'), 'none' => ''])->setMaxResults(60)->getResult();
        $soon = [];
        $past = [];
        foreach ($rows as $e) {
            /** @var Event $e */
            $mine = $e->getOwner() === $me ? null : $this->em->getRepository(EventAttendee::class)->findOneBy(['event' => $e, 'member' => $me]);
            $row = static fn (\DateTimeImmutable $day) => ['id' => $e->getId(), 'day' => $day->format('Y-m-d'), 'title' => $e->getTitle(), 'start' => $e->getStart()];
            $next = Recurrence::occurrences($e, new \DateTimeImmutable('today'), new \DateTimeImmutable('+1 year'), Workdays::state($this->em))[0][0] ?? null;
            if (null !== $next && !$mine?->isOut($next)) {
                $soon[] = $row($next);
            } elseif ('' === $e->getRepeat() && $e->getEndsAt() < new \DateTimeImmutable('today') && !$mine?->isOut($e->getStartsAt())) {
                $past[] = $row($e->getStartsAt()) + ['past' => true];
            }
        }
        usort($soon, static fn (array $x, array $y) => [$x['day'], $x['start']] <=> [$y['day'], $y['start']]);

        return [...\array_slice($soon, 0, 5), ...\array_slice($past, 0, 10)];
    }

    #[Route('/suggest', methods: ['GET'])]
    public function suggest(Request $r): JsonResponse
    {
        $q = mb_strtolower(trim(self::str($r->query->get('q'))));
        if ('' === $q) {
            return new JsonResponse([]);
        }
        $hits = [];
        foreach ($this->contacts->all($this->me(), $this->box($r->query->get('account'))) as $c) {
            $name = mb_strtolower(trim($c->getName().' '.$c->getCompany()));
            $rank = match (true) {
                str_starts_with($name, $q) || str_starts_with($c->getAddress(), $q) => 0,
                (bool) preg_match('/\b'.preg_quote($q, '/').'/u', $name) => 1,
                str_contains($name, $q) || str_contains($c->getAddress(), $q) => 2,
                default => 9,
            };
            if ($rank < 9) {
                $hits[] = [$rank, ['name' => $c->getName() === $c->getAddress() ? '' : $c->getName(), 'addr' => $c->getAddress()]];
            }
        }
        usort($hits, static fn ($a, $b) => $a[0] <=> $b[0] ?: strcasecmp($a[1]['name'], $b[1]['name']));

        return new JsonResponse(\array_slice(array_column($hits, 1), 0, 6));
    }

    /** @param array<string, mixed> $b */
    private static function check(array $b, bool $new): ?string
    {
        if (($new || isset($b['address'])) && !filter_var(trim(self::str($b['address'] ?? '')), FILTER_VALIDATE_EMAIL)) {
            return 'contact.bad_address';
        }
        if (($new || isset($b['name'])) && '' === trim(self::str($b['name'] ?? ''))) {
            return 'contact.no_name';
        }
        $day = trim(self::str($b['birthday'] ?? ''));

        return '' !== $day && null === Contact::parseBirthday($day) ? 'contact.bad_birthday' : null;
    }

    private function box(mixed $id): ?MailAccount
    {
        if (!is_numeric($id) || (int) $id <= 0) {
            return null;
        }
        $a = $this->em->find(MailAccount::class, (int) $id);
        if (null === $a || !$this->mail->canUse($this->me(), $a)) {
            throw $this->createNotFoundException();
        }

        return $a;
    }

    private function contact(int $id, bool $withDeleted = false): Contact
    {
        $c = $this->em->find(Contact::class, $id);
        if (null === $c || !$this->contacts->maySee($this->me(), $c) || (!$withDeleted && $c->isDeleted())) {
            throw $this->createNotFoundException();
        }

        return $c;
    }

    /** @param list<Contact> $l */
    private function json_(array $l): JsonResponse
    {
        return new JsonResponse(array_map(static fn (Contact $c) => $c->json(), $l));
    }
}
