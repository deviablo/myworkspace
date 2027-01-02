<?php

declare(strict_types=1);

namespace App\Entity;

use App\Language\Languages;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Mime\Address;

#[ORM\Entity]
#[ORM\Table(name: 'event_guests')]
#[ORM\UniqueConstraint(columns: ['event_id', 'email'])]
#[ORM\Index(columns: ['token_hash'])]
class EventGuest
{
    public const STATUS = ['open', 'yes', 'maybe', 'no'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 10)]
    private string $status = 'open';

    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $respondedAt = null;

    #[ORM\Column(length: 2, options: ['default' => 'de'])]
    private string $language = 'de';

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Event::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Event $event,
        #[ORM\Column(length: 200)]
        private string $email,
        #[ORM\Column(length: 120)]
        private string $name,
        string $token,
    ) {
        $this->email = mb_strtolower(trim($email));
        $this->name = mb_substr(trim($name), 0, 120);
        $this->tokenHash = hash('sha256', $token);
    }

    public function copyTo(Event $e): self
    {
        $x = new self($e, $this->email, $this->name, bin2hex(random_bytes(16)));
        $x->status = $this->status;
        $x->language = $this->language;
        $x->respondedAt = $this->respondedAt;

        return $x;
    }

    public static function hash(string $token): string { return hash('sha256', $token); }
    public function getLanguage(): string { return $this->language; }
    public function setLanguage(string $l): void { $this->language = Languages::valid($l) ? $l : $this->language; }
    public function getId(): ?int { return $this->id; }
    public function getEvent(): Event { return $this->event; }
    public function getEmail(): string { return $this->email; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = mb_substr(trim($n), 0, 120); }
    public function getStatus(): string { return $this->status; }
    public function respond(string $s): void { $this->status = \in_array($s, self::STATUS, true) ? $s : 'open'; $this->respondedAt = new \DateTimeImmutable(); }
    public function reset(): void { $this->status = 'open'; $this->respondedAt = null; }
    public function getRespondedAt(): ?\DateTimeImmutable { return $this->respondedAt; }
    public function newToken(string $token): void { $this->tokenHash = hash('sha256', $token); }
    /** As an object, because a name containing "<" would break an address assembled as text */
    public function address(): Address { return new Address($this->email, $this->name); }
}
