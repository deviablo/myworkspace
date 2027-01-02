<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A contact belongs to exactly one address book: a person's own (owner) or that of a shared mailbox (account), where its email
 * address is unique. Deleted ones stay as a marker so that they do not come back with the next mail.
 */
#[ORM\Entity]
#[ORM\Table(name: 'contacts')]
#[ORM\Index(columns: ['address'])]
class Contact
{
    public const FIELDS = ['name' => 120, 'position' => 80, 'company' => 120, 'phone' => 40, 'birthday' => 10, 'street' => 120, 'zip' => 10, 'city' => 80, 'note' => 4000];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name = '';

    #[ORM\Column(length: 80, options: ['default' => ''])]
    private string $position = '';

    #[ORM\Column(length: 120, options: ['default' => ''])]
    private string $company = '';

    #[ORM\Column(length: 40, options: ['default' => ''])]
    private string $phone = '';

    /** "1990-03-14", or "03-14" without a year */
    #[ORM\Column(length: 10, options: ['default' => ''])]
    private string $birthday = '';

    #[ORM\Column(length: 120, options: ['default' => ''])]
    private string $street = '';

    #[ORM\Column(length: 10, options: ['default' => ''])]
    private string $zip = '';

    #[ORM\Column(length: 80, options: ['default' => ''])]
    private string $city = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $note = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $deleted = false;

    #[ORM\Column(length: 200)]
    private string $address = '';

    private function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Member $owner,
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?MailAccount $account,
        string $address,
        string $name,
    ) {
        $this->setAddress($address);
        $this->set('name', $name);
    }

    public static function own(Member $m, string $address, string $name): self { return new self($m, null, $address, $name); }
    public static function ofBox(MailAccount $a, string $address, string $name): self { return new self(null, $a, $address, $name); }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): ?Member { return $this->owner; }
    public function getAccount(): ?MailAccount { return $this->account; }
    public function giveTo(Member $m): void
    {
        $this->owner = $m;
        $this->account = null;
    }

    public function getAddress(): string { return $this->address; }
    public function setAddress(string $a): void { $this->address = mb_strtolower(trim($a)); }
    public function getName(): string { return $this->name; }
    public function getCompany(): string { return $this->company; }
    public function getBirthday(): string { return $this->birthday; }
    public function isDeleted(): bool { return $this->deleted; }
    public function setDeleted(bool $d): void { $this->deleted = $d; }

    public function set(string $field, string $v): void
    {
        $v = mb_substr(trim($v), 0, self::FIELDS[$field] ?? 0);
        match ($field) {
            'name' => $this->name = $v ?: mb_substr($this->address, 0, 120),
            'position' => $this->position = $v,
            'company' => $this->company = $v,
            'phone' => $this->phone = $v,
            'birthday' => $this->birthday = $v,
            'street' => $this->street = $v,
            'zip' => $this->zip = $v,
            'city' => $this->city = $v,
            'note' => $this->note = $v,
            default => null,
        };
    }

    /** @return array<string, string|int|null> */
    public function json(): array
    {
        return ['id' => $this->id, 'box' => $this->account?->getId(), 'address' => $this->address, 'name' => $this->name, 'position' => $this->position, 'company' => $this->company, 'phone' => $this->phone,
            'birthday' => $this->birthday, 'street' => $this->street, 'zip' => $this->zip, 'city' => $this->city, 'note' => $this->note];
    }

    /** @return array{0: int, 1: int, 2: ?int}|null day, month, year; null for impossible dates */
    public static function parseBirthday(string $s): ?array
    {
        if (!preg_match('/^(?:(\d{4})-)?(\d{2})-(\d{2})$/', trim($s), $m)) {
            return null;
        }
        [$y, $mo, $d] = ['' === $m[1] ? null : (int) $m[1], (int) $m[2], (int) $m[3]];
        if (!checkdate($mo, $d, $y ?? 2000) || (null !== $y && ($y < 1900 || $y > (int) date('Y')))) {
            return null;
        }

        return [$d, $mo, $y];
    }
}
