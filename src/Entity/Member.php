<?php

declare(strict_types=1);

namespace App\Entity;

use App\Language\Languages;
use App\Security\Crypto;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\PreferredProviderInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'members')]
class Member implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface, PreferredProviderInterface
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_USER = 'user';
    public const MAX_PEOPLE = 10;
    public const USUAL = [540, 1020];
    public const COLORS = ['#3b82c4', '#2e9d76', '#c2457a', '#7a6ff0', '#e8a33d', '#2a9db0', '#5f8f3a', '#8a6a4f', '#d0603a', '#9b59b6'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 40, unique: true)]
    private string $login;

    #[ORM\Column(length: 7)]
    private string $color;

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $passwordAt = null;

    #[ORM\Column(length: 10)]
    private string $role = self::ROLE_USER;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $totpSecret = null;

    /** @var Collection<int, Passkey> */
    #[ORM\OneToMany(targetEntity: Passkey::class, mappedBy: 'member')]
    private Collection $passkeys;

    /** @var list<string> hashes of the backup codes */
    #[ORM\Column(type: Types::JSON)]
    private array $backupCodes = [];

    /** Last used time step, so that each code works only once: App\Security\SingleUseTotp */
    #[ORM\Column(options: ['default' => 0])]
    private int $totpStep = 0;

    /** Changed only through App\Security\CodeTries */
    #[ORM\Column(options: ['default' => 0])]
    private int $codeTries = 0;
    #[ORM\Column(options: ['default' => 0])]
    private int $codeRounds = 0;
    #[ORM\Column(options: ['default' => 0])]
    private int $codeUntil = 0;

    /** @var list<int> 0 = Monday … 6 = Sunday */
    #[ORM\Column(type: Types::JSON)]
    private array $workdays = [0, 1, 2, 3, 4];

    /** @var list<int> */
    #[ORM\Column(type: Types::JSON)]
    private array $homeofficeDays = [];

    /** @var list<array{int, int}> start and end per weekday in minutes from midnight; kept when a day becomes a day off */
    #[ORM\Column(type: Types::JSON)]
    private array $hours = [self::USUAL, self::USUAL, self::USUAL, self::USUAL, self::USUAL, self::USUAL, self::USUAL];

    #[ORM\Column(options: ['default' => true])]
    private bool $showDetails = true;

    #[ORM\Column(length: 2, options: ['default' => 'de'])]
    private string $language = 'de';

    /** @var array<string, bool> notifications: only what differs from the default */
    #[ORM\Column(type: Types::JSON)]
    private array $push = [];

    /** Version for fetching var/avatars/<id>.jpg, null = letter on a colour */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $avatar = null;

    /** Email signature while the person has no private mailbox (otherwise in MailAccount), set by the admin */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $signature = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastActiveAt = null;

    public function __construct(string $name, string $login, string $color, string $role = self::ROLE_USER)
    {
        $this->name = $name;
        $this->login = mb_strtolower($login);
        $this->color = $color;
        $this->role = $role;
        $this->createdAt = \App\Tasks\Clock::now();
        $this->passkeys = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
    public function getFirstName(): string { return explode(' ', $this->name)[0]; }
    public function getLogin(): string { return $this->login; }
    public function setLogin(string $l): void { $this->login = $l; }
    public function getColor(): string { return $this->color; }
    public function setColor(string $color): void { $this->color = $color; }
    public function getRole(): string { return $this->role; }
    public function setRole(string $role): void { $this->role = $role; }
    public function isAdmin(): bool { return self::ROLE_ADMIN === $this->role; }
    /** @return list<int> */
    public function getWorkdays(): array { return $this->workdays; }
    /** @param list<int> $d */
    public function setWorkdays(array $d): void { $this->workdays = array_values(array_unique(array_map('intval', $d))); sort($this->workdays); $this->homeofficeDays = array_values(array_intersect($this->homeofficeDays, $this->workdays)); }
    /** @return list<int> */
    public function getHomeofficeDays(): array { return $this->homeofficeDays; }
    /** @return list<array{int, int}> */
    public function getHours(): array { return $this->hours; }
    /** @return array{int, int} working hours on this weekday */
    public function hoursOn(int $weekday): array { return $this->hours[$weekday] ?? self::USUAL; }

    public function setHoursOn(int $weekday, int $start, int $end): bool
    {
        if ($weekday < 0 || $weekday > 6 || $start < 300 || $end > 1320 || $end - $start < 60 || 0 !== $start % 15 || 0 !== $end % 15) {
            return false;
        }
        $h = $this->hours;
        $h[$weekday] = [$start, $end];
        $this->hours = $h;

        return true;
    }

    public function setWorkHours(int $start, int $end): void
    {
        for ($d = 0; $d < 7; ++$d) {
            $this->setHoursOn($d, $start, $end);
        }
    }

    /** @param list<int> $d Monday to Friday only */
    public function setHomeofficeDays(array $d): void { $this->homeofficeDays = array_values(array_intersect(array_unique(array_map('intval', $d)), $this->workdays)); sort($this->homeofficeDays); }
    public function isShowDetails(): bool { return $this->showDetails; }
    public function setShowDetails(bool $v): void { $this->showDetails = $v; }
    /** @return list<string> */
    /** Everything about events is on; new mail is off at first, otherwise it would ring all day */
    public function wantsPush(string $kind): bool { return $this->push[$kind] ?? 'mail' !== $kind; }
    public function setPush(string $kind, bool $on): void { $this->push[$kind] = $on; }
    /** @return array<string, bool> */
    public function getPushKinds(): array { return array_combine(\App\Push\Push::KINDS, array_map($this->wantsPush(...), \App\Push\Push::KINDS)); }
    public function getLanguage(): string { return $this->language; }
    public function setLanguage(string $l): void { $this->language = Languages::valid($l) ? $l : $this->language; }
    public function getAvatar(): ?string { return $this->avatar; }
    public function setAvatar(?string $v): void { $this->avatar = $v; }
    public function getSignature(): string { return $this->signature ?? ''; }
    public function setSignature(string $s): void { $this->signature = $s; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastActiveAt(): ?\DateTimeImmutable { return $this->lastActiveAt; }
    public function touch(): void { $this->lastActiveAt = new \DateTimeImmutable(); }

    public function getUserIdentifier(): string { return $this->login; }
    public function getRoles(): array { return $this->isAdmin() ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER']; }
    public function proof(): string { return hash('sha256', $this->id.'|'.$this->password); }
    public function getPassword(): string { return $this->password; }
    public function setPassword(string $hash): void { $this->password = $hash; $this->passwordAt = \App\Tasks\Clock::now(); }
    public function getPasswordAt(): ?\DateTimeImmutable { return $this->passwordAt; }
    public function eraseCredentials(): void {}

    public function setTotpSecret(?string $plain): void { $this->totpSecret = null === $plain ? null : Crypto::encrypt($plain); }
    /** @return list<Passkey> */
    public function getPasskeys(): array { return array_values($this->passkeys->toArray()); }
    public function getPreferredTwoFactorProvider(): ?string { return $this->passkeys->isEmpty() ? null : 'passkey'; }
    public function hasTotp(): bool { return null !== $this->totpSecret; }
    public function isTotpAuthenticationEnabled(): bool { return null !== $this->totpSecret; }
    public function getTotpAuthenticationUsername(): string { return $this->login; }
    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        return null === $this->totpSecret ? null : new TotpConfiguration(Crypto::decrypt($this->totpSecret), TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    /** @param list<string> $plainCodes */
    public function setBackupCodes(array $plainCodes): void
    {
        $this->backupCodes = array_map(static fn (string $c) => password_hash(self::normCode($c), PASSWORD_DEFAULT), $plainCodes);
    }
    public function countBackupCodes(): int { return \count($this->backupCodes); }
    public function isBackupCode(string $code): bool { return null !== $this->findBackupCode($code); }
    public function invalidateBackupCode(string $code): void
    {
        $i = $this->findBackupCode($code);
        if (null !== $i) {
            unset($this->backupCodes[$i]);
            $this->backupCodes = array_values($this->backupCodes);
        }
    }
    private function findBackupCode(string $code): ?int
    {
        foreach ($this->backupCodes as $i => $hash) {
            if (password_verify(self::normCode($code), $hash)) {
                return $i;
            }
        }

        return null;
    }
    private static function normCode(string $c): string { return strtoupper(str_replace(['-', ' '], '', $c)); }
}
