<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Language\Format;
use App\Service\AppIcon;
use App\Service\Theme;
use Doctrine\ORM\EntityManagerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class WorkspaceExtension extends AbstractExtension
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly InstallState $state, private readonly Format $format) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('workspace_name', $this->name(...)),
            new TwigFunction('workspace_theme', $this->theme(...), ['is_safe' => ['html']]),
            new TwigFunction('workspace_theme_css', Theme::css(...)),
            new TwigFunction('workspace_favicon', $this->favicon(...)),
            new TwigFunction('workspace_icon', $this->icon(...)),
            new TwigFunction('format_date', $this->format->date(...)),
        ];
    }

    /** Before the colour is chosen during setup there is no database */
    public function accent(): string
    {
        try {
            return $this->em->find(WorkspaceSettings::class, 1)?->getAccent() ?? Theme::DEFAULT;
        } catch (\Throwable) {
            return Theme::DEFAULT;
        }
    }

    public function theme(): string
    {
        return '<style id="ws-theme">'.Theme::css($this->accent()).'</style>';
    }

    public function favicon(?string $accent = null): string
    {
        return AppIcon::favicon($accent ?? $this->accent());
    }

    public function icon(string $kind = 'any', int $size = 192): string
    {
        return AppIcon::png($kind, $size, $this->accent());
    }

    public function language(): string
    {
        try {
            return $this->state->isInstalled() ? $this->em->find(WorkspaceSettings::class, 1)?->getLanguage() ?? 'de' : 'de';
        } catch (\Throwable) {
            return 'de';
        }
    }

    public function name(): string
    {
        if (!$this->state->isInstalled()) {
            return WorkspaceSettings::NAME;
        }
        try {
            return $this->em->find(WorkspaceSettings::class, 1)?->getName() ?: WorkspaceSettings::NAME;
        } catch (\Throwable) {
            return WorkspaceSettings::NAME;
        }
    }
}
