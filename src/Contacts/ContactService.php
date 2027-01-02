<?php

declare(strict_types=1);

namespace App\Contacts;

use App\Entity\Contact;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Mail\MailService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Address books: every person has one for all their own mailboxes, and nobody else sees it, not even an admin.
 * Every shared mailbox has its own, which everyone using that mailbox can see and edit.
 */
final class ContactService
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail) {}

    /** @return array<string, Member|MailAccount> the book a contact from this mailbox belongs to */
    private static function book(Member $me, ?MailAccount $from): array
    {
        return null !== $from && $from->isShared() ? ['account' => $from] : ['owner' => $me];
    }

    /** @return list<Contact> by name */
    public function all(Member $me, ?MailAccount $from): array
    {
        return self::sorted($this->em->getRepository(Contact::class)->findBy(self::book($me, $from) + ['deleted' => false]));
    }

    /** @return list<Contact> from all address books the person has access to */
    public function everywhere(Member $me): array
    {
        $boxes = array_values(array_filter($this->mail->accounts($me), static fn (MailAccount $a) => $a->isShared()));

        return self::sorted([...$this->all($me, null), ...($boxes ? $this->em->getRepository(Contact::class)->findBy(['account' => $boxes, 'deleted' => false]) : [])]);
    }

    public function maySee(Member $me, Contact $c): bool
    {
        return $c->getOwner() === $me || (null !== $c->getAccount() && $this->mail->canUse($me, $c->getAccount()));
    }

    public function find(Member $me, ?MailAccount $from, string $address, bool $withDeleted = false): ?Contact
    {
        $c = $this->em->getRepository(Contact::class)->findOneBy(self::book($me, $from) + ['address' => mb_strtolower(trim($address))]);

        return null !== $c && ($withDeleted || !$c->isDeleted()) ? $c : null;
    }

    public function make(Member $me, ?MailAccount $from, string $address, string $name): Contact
    {
        return null !== $from && $from->isShared() ? Contact::ofBox($from, $address, $name) : Contact::own($me, $address, $name);
    }

    /**
     * Contacts that already exist or were deleted stay unchanged.
     *
     * @param list<array{name: string, addr: string}> $people
     */
    public function collect(Member $me, MailAccount $from, array $people): void
    {
        $own = array_map(static fn (MailAccount $a) => mb_strtolower($a->getAddress()), $this->em->getRepository(MailAccount::class)->findAll());
        foreach ($people as $p) {
            $addr = mb_strtolower(trim($p['addr']));
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL) || \in_array($addr, $own, true) || preg_match('/^(no-?reply|mailer-daemon|postmaster)@/', $addr) || null !== $this->find($me, $from, $addr, true)) {
                continue;
            }
            $this->em->persist($this->make($me, $from, $addr, $p['name']));
            $this->em->flush();
        }
    }

    /**
     * Only from the person's own contacts.
     *
     * @return array<string, list<array{name: string, id: int}>>
     */
    public function birthdays(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach ($this->all($me, null) as $c) {
            $b = Contact::parseBirthday($c->getBirthday());
            if (null === $b) {
                continue;
            }
            [$d, $mo] = $b;
            for ($year = (int) $from->format('Y'); $year <= (int) $to->format('Y'); ++$year) {
                // 29 February birthdays appear on the 28th in years without a leap day
                $day = 2 === $mo && 29 === $d && !checkdate(2, 29, $year) ? 28 : $d;
                $date = new \DateTimeImmutable(\sprintf('%04d-%02d-%02d', $year, $mo, $day));
                if ($date >= $from && $date < $to) {
                    $out[$date->format('Y-m-d')][] = ['name' => $c->getName(), 'id' => (int) $c->getId()];
                }
            }
        }

        return $out;
    }

    /**
     * @param list<Contact> $l
     *
     * @return list<Contact>
     */
    private static function sorted(array $l): array
    {
        usort($l, static fn (Contact $a, Contact $b) => strcasecmp($a->getName(), $b->getName()));

        return $l;
    }
}
