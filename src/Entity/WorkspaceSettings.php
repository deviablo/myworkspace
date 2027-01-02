<?php

declare(strict_types=1);

namespace App\Entity;

use App\Language\Languages;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'workspace')]
class WorkspaceSettings
{
    public const NAME = 'My Workspace';

    public const STATES = ['Baden-Württemberg', 'Bayern', 'Berlin', 'Brandenburg', 'Bremen', 'Hamburg', 'Hessen', 'Mecklenburg-Vorpommern', 'Niedersachsen', 'Nordrhein-Westfalen', 'Rheinland-Pfalz', 'Saarland', 'Sachsen', 'Sachsen-Anhalt', 'Schleswig-Holstein', 'Thüringen'];

    #[ORM\Id, ORM\Column]
    private int $id = 1;


    #[ORM\Column(length: 40)]
    private string $holidayState = '';

    /** Only used where there is no person */
    #[ORM\Column(length: 2, options: ['default' => 'de'])]
    private string $language = 'de';

    #[ORM\Column(length: 7, options: ['default' => '#e95420'])]
    private string $accent = '#e95420';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCronRun = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $backupDownloadedAt = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $updateHint = true;

    /** Before this day only exceptions are known */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $presenceSince = null;

    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $presenceFixed = null;

    public function __construct()
    {
        $this->presenceSince = new \DateTimeImmutable('today');
        $this->presenceFixed = new \DateTimeImmutable('yesterday');
    }

    public function getName(): string { return self::NAME; }
    public function getLanguage(): string { return $this->language; }
    public function setLanguage(string $l): void { $this->language = Languages::valid($l) ? $l : $this->language; }
    public function getAccent(): string { return $this->accent; }
    public function setAccent(string $hex): void { $this->accent = \App\Service\Theme::valid(strtolower($hex)) ? strtolower($hex) : \App\Service\Theme::DEFAULT; }
    public function getHolidayState(): string { return $this->holidayState; }
    public function setHolidayState(string $s): void
    {
        if ('' !== $s && !\in_array($s, self::STATES, true)) {
            throw new \InvalidArgumentException('admin.bad_state');
        }
        $this->holidayState = $s;
    }
    public function getLastCronRun(): ?\DateTimeImmutable { return $this->lastCronRun; }
    public function setLastCronRun(\DateTimeImmutable $t): void { $this->lastCronRun = $t; }
    public function getPresenceSince(): \DateTimeImmutable { return $this->presenceSince ?? new \DateTimeImmutable('today'); }
    public function getPresenceFixed(): \DateTimeImmutable { return $this->presenceFixed ?? $this->getPresenceSince()->modify('-1 day'); }
    public function setPresenceSince(\DateTimeImmutable $d): void { $this->presenceSince = $d; }
    public function setPresenceFixed(\DateTimeImmutable $d): void { $this->presenceFixed = $d; }
    public function wantsUpdateHint(): bool { return $this->updateHint; }
    public function setUpdateHint(bool $on): void { $this->updateHint = $on; }
    public function getBackupDownloadedAt(): ?\DateTimeImmutable { return $this->backupDownloadedAt; }
    public function setBackupDownloadedAt(\DateTimeImmutable $t): void { $this->backupDownloadedAt = $t; }
}
