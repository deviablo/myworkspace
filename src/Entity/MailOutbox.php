<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Mails that could not be sent; the cron job keeps trying. Content is encrypted. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_outbox')]
class MailOutbox
{
    /** Waiting; handed over but not confirmed; given up. Only waiting mails are still sent. */
    public const WAITS = 0, MAYBE = 1, FAILED = 2;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(options: ['default' => self::WAITS])]
    private int $state = self::WAITS;

    /** Copy for the drafts folder: 0 not yet, 1 started, 2 stored. If a run dies at 1, only the notice follows. */
    #[ORM\Column(options: ['default' => 0])]
    private int $copied = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $tries = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextTry = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
        #[ORM\Column(type: Types::TEXT)]
        private string $payload,
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Member $sender,
        /** Recipients and subject as encrypted JSON; the mail itself does not name blind copies */
        #[ORM\Column(type: Types::TEXT)]
        private string $envelope,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAccount(): MailAccount { return $this->account; }
    public static function pause(int $tries): int { return min(360, 5 * 2 ** min($tries, 10)); }
    public function getError(): ?string { return $this->error; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
