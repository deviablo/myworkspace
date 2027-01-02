<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'push_devices')]
class PushDevice
{
    public const MAX = MemberSession::MAX;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    #[ORM\Column(type: Types::TEXT)]
    private string $endpoint;

    /** The endpoint is too long for a unique index, hence the hash */
    #[ORM\Column(length: 64, unique: true)]
    private string $hash;

    #[ORM\Column(length: 100)]
    private string $p256dh = '';

    #[ORM\Column(length: 40)]
    private string $auth = '';

    /** Last seen session: when it is signed out, delivery ends */
    #[ORM\Column(length: 128)]
    private string $session = '';

    #[ORM\Column(length: 160)]
    private string $agent = '';

    #[ORM\Column]
    private \DateTimeImmutable $lastSeen;

    public function __construct(Member $member, string $endpoint)
    {
        $this->member = $member;
        $this->endpoint = $endpoint;
        $this->hash = self::hash($endpoint);
        $this->lastSeen = new \DateTimeImmutable();
    }

    public static function hash(string $endpoint): string { return hash('sha256', $endpoint); }

    public function seen(Member $m, string $p256dh, string $auth, string $session, string $agent): void
    {
        [$this->member, $this->p256dh, $this->auth, $this->session, $this->agent] = [$m, $p256dh, $auth, $session, mb_substr($agent, 0, 160)];
        $this->lastSeen = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getEndpoint(): string { return $this->endpoint; }
    public function getP256dh(): string { return $this->p256dh; }
    public function getAuth(): string { return $this->auth; }
    public function getSession(): string { return $this->session; }
    public function getAgent(): string { return $this->agent; }
    public function getLastSeen(): \DateTimeImmutable { return $this->lastSeen; }
    public function key(): string { return substr(hash('sha256', 'push'.$this->hash), 0, 16); }
}
