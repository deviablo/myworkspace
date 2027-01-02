<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Crypto;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Personal accounts belong to one person, shared mailboxes have no owner, only an access list. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_accounts')]
class MailAccount
{
    public const PROTECTED = 'protected';
    public const SHARED = 'shared';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Member $owner;

    /** Prepared for an invited person; they get the mailbox when they accept */
    #[ORM\ManyToOne(targetEntity: Invitation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Invitation $invitation = null;

    #[ORM\Column(length: 10)]
    private string $kind;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(length: 200)]
    private string $address;

    #[ORM\Column(length: 100)]
    private string $displayName;

    #[ORM\Column(length: 200)]
    private string $imapHost = '';

    #[ORM\Column]
    private int $imapPort = 993;

    /** ssl | starttls | none */
    #[ORM\Column(length: 10)]
    private string $imapSecurity = 'ssl';

    #[ORM\Column(length: 200)]
    private string $smtpHost = '';

    #[ORM\Column]
    private int $smtpPort = 465;

    #[ORM\Column(length: 10)]
    private string $smtpSecurity = 'ssl';

    #[ORM\Column(length: 200)]
    private string $login = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $secret = '';

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $setupBy = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $failCount = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextCheck = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $unread = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    /** Version for fetching var/avatars/box-<id>.jpg, null = letter */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $avatar = null;

    /** Rules: highest inbox UID already checked (null = start from now) */
    #[ORM\Column(nullable: true)]
    private ?int $rulesUid = null;

    #[ORM\Column(nullable: true)]
    private ?int $pushUid = null;

    /** The person's main mailbox: sends invitations, and its signature is used in shared mailboxes */
    #[ORM\Column(options: ['default' => false])]
    private bool $main = false;

    /** null = the person's signature */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $signature = null;

    public function __construct(?Member $owner, string $kind, string $name, string $address, string $displayName)
    {
        $this->owner = $owner;
        $this->kind = self::SHARED === $kind ? self::SHARED : self::PROTECTED;
        $this->name = mb_substr($name, 0, 60);
        $this->address = mb_strtolower(trim($address));
        $this->displayName = mb_substr($displayName, 0, 100);
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): ?Member { return $this->owner; }
    public function getInvitation(): ?Invitation { return $this->invitation; }
    public function setInvitation(?Invitation $i): void { $this->invitation = $i; }
    public function assignTo(Member $m): void { $this->owner = $m; $this->invitation = null; }
    public function setOwner(?Member $m): void { $this->owner = $m; }
    public function isMain(): bool { return $this->main; }
    public function setMain(bool $on): void { $this->main = $on && !$this->isShared(); }
    public function getSignature(): string { return $this->signature ?? $this->owner?->getSignature() ?? $this->invitation?->getSignature() ?? ''; }
    public function setSignature(string $s): void { $this->signature = $s; }
    public function getKind(): string { return $this->kind; }
    public function isShared(): bool { return self::SHARED === $this->kind; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = mb_substr($n, 0, 60); }
    public function getAddress(): string { return $this->address; }
    public function getDisplayName(): string { return $this->displayName; }
    public function setDisplayName(string $n): void { $this->displayName = mb_substr($n, 0, 100); }
    public function getImapHost(): string { return $this->imapHost; }
    public function getImapPort(): int { return $this->imapPort; }
    public function getImapSecurity(): string { return $this->imapSecurity; }
    public function getSmtpHost(): string { return $this->smtpHost; }
    public function getSmtpPort(): int { return $this->smtpPort; }
    public function getSmtpSecurity(): string { return $this->smtpSecurity; }
    public function getLogin(): string { return $this->login; }
    public function setServer(string $imapHost, int $imapPort, string $imapSec, string $smtpHost, int $smtpPort, string $smtpSec, string $login): void
    {
        $this->imapHost = trim($imapHost);
        $this->imapPort = $imapPort;
        $this->imapSecurity = \in_array($imapSec, ['ssl', 'starttls', 'none'], true) ? $imapSec : 'ssl';
        $this->smtpHost = trim($smtpHost);
        $this->smtpPort = $smtpPort;
        $this->smtpSecurity = \in_array($smtpSec, ['ssl', 'starttls', 'none'], true) ? $smtpSec : 'ssl';
        $this->login = trim($login);
    }
    public function setPassword(string $plain): void { $this->secret = Crypto::encrypt($plain); }
    public function getPassword(): string { return '' === $this->secret ? '' : Crypto::decrypt($this->secret); }
    public function setSetupBy(?Member $m): void { $this->setupBy = $m; }
    public function getError(): ?string { return $this->error; }
    /** Retries less often after errors, so that the provider does not extend a block */
    public function fail(string $error): void
    {
        $this->error = mb_substr($error, 0, 200);
        ++$this->failCount;
        $this->nextCheck = new \DateTimeImmutable('+'.min(60, 2 ** min($this->failCount, 6)).' minutes');
    }
    public function ok(): void { $this->error = null; $this->failCount = 0; $this->nextCheck = null; }
    public function getNextCheck(): ?\DateTimeImmutable { return $this->nextCheck; }
    public function getUnread(): int { return $this->unread; }
    public function setUnread(int $n): void { $this->unread = $n; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): void { $this->position = $p; }
    public function getAvatar(): ?string { return $this->avatar; }
    public function getPushUid(): ?int { return $this->pushUid; }
    public function setPushUid(?int $u): void { $this->pushUid = $u; }
    public function getRulesUid(): ?int { return $this->rulesUid; }
    public function setRulesUid(?int $u): void { $this->rulesUid = $u; }
    public function setAvatar(?string $v): void { $this->avatar = $v; }
    public function isDemo(): bool { return 'demo' === $this->imapHost; }
}
