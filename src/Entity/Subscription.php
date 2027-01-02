<?php

declare(strict_types=1);

namespace App\Entity;

use App\Calendar\Subscriptions;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'subscriptions')]
class Subscription
{
    public const MAX = 3;
    public const COLORS = ['#7a6ff0', '#2a9db0', '#c2457a'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $fetchedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextFetch = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $fails = 0;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(length: 200, options: ['default' => ''])]
    private string $etag = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $blocking = false;

    #[ORM\Column(options: ['default' => true])]
    private bool $shown = true;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        #[ORM\Column(length: 1000)]
        private string $url,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column(length: 9)]
        private string $color,
    ) {
        $this->setName($name);
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getUrl(): string { return $this->url; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = mb_substr(trim($n), 0, 120) ?: $this->name; }
    public function getColor(): string { return $this->color; }
    public function isBlocking(): bool { return $this->blocking; }
    public function setBlocking(bool $b): void { $this->blocking = $b; }
    public function setShown(bool $s): void { $this->shown = $s; }
    /** @return array<string, mixed> for the person themselves */
    public function json(): array { return ['id' => $this->id, 'name' => $this->name, 'color' => $this->color, 'url' => $this->url, 'error' => $this->error, 'blocking' => $this->blocking, 'shown' => $this->shown]; }
    public function getError(): ?string { return $this->error; }
    public function getEtag(): string { return $this->etag; }
    /** Before fetching: counts as an error until it succeeds, so it is already recorded if the server dies midway. */
    public function begin(): void
    {
        $this->nextFetch = new \DateTimeImmutable('+'.(Subscriptions::REFRESH_MINUTES * 2 ** min($this->fails, 5)).' minutes');
        ++$this->fails;
    }
    public function getNextFetch(): ?\DateTimeImmutable { return $this->nextFetch; }
    public function fetched(string $etag, bool $cut = false): void { $this->fetchedAt = new \DateTimeImmutable(); $this->nextFetch = new \DateTimeImmutable('+'.Subscriptions::REFRESH_MINUTES.' minutes'); $this->fails = 0; $this->error = $cut ? Subscriptions::CUT : null; $this->etag = mb_substr($etag, 0, 200); }
    public function failed(string $e): void { $this->fetchedAt = new \DateTimeImmutable(); $this->error = mb_substr($e, 0, 200); }
}
