<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Invitation link: valid for 7 days and only once. Only the hash of the token is stored. */
#[ORM\Entity]
#[ORM\Table(name: 'invitations')]
class Invitation
{
    public const VALID_DAYS = 7;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 40)]
    private string $login;

    #[ORM\Column(length: 7)]
    private string $color;

    #[ORM\Column(length: 10)]
    private string $role;

    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Member $resetFor = null;

    #[ORM\Column(length: 80, options: ['default' => ''])]
    private string $inviter = '';

    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::TEXT, nullable: true)]
    private ?string $signature = null;

    /** @var list<int> shared mailboxes the person gets access to */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    private ?array $sharedBoxes = null;

    public function __construct(string $name, string $login, string $color, string $role, string $token, ?Member $resetFor = null)
    {
        $this->name = $name;
        $this->login = $login;
        $this->color = $color;
        $this->role = $role;
        $this->tokenHash = self::hash($token);
        $this->expiresAt = new \DateTimeImmutable('+'.self::VALID_DAYS.' days');
        $this->resetFor = $resetFor;
    }

    public static function hash(string $token): string { return hash('sha256', $token); }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = $n; }
    public function getLogin(): string { return $this->login; }
    public function setLogin(string $l): void { $this->login = $l; }
    public function getColor(): string { return $this->color; }
    public function setColor(string $c): void { $this->color = $c; }
    public function getRole(): string { return $this->role; }
    public function setRole(string $r): void { $this->role = $r; }

    public function renew(string $token): void
    {
        $this->tokenHash = self::hash($token);
        $this->expiresAt = new \DateTimeImmutable('+'.self::VALID_DAYS.' days');
    }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function isExpired(): bool { return $this->expiresAt < new \DateTimeImmutable(); }
    public function getResetFor(): ?Member { return $this->resetFor; }
    public function setResetFor(Member $m): void { $this->resetFor = $m; }
    public function getInviter(): string { return $this->inviter; }
    public function setInviter(string $n): void { $this->inviter = mb_substr($n, 0, 80); }
    public function getFirstName(): string { return explode(' ', $this->name)[0]; }
    public function getSignature(): string { return $this->signature ?? ''; }
    public function setSignature(string $s): void { $this->signature = $s; }
    /** @return list<int> */
    public function getSharedBoxes(): array { return array_map('intval', $this->sharedBoxes ?? []); }
    /** @param list<int> $ids */
    public function setSharedBoxes(array $ids): void { $this->sharedBoxes = array_values(array_unique(array_map('intval', $ids))); }
}
