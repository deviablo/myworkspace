<?php

declare(strict_types=1);

namespace App\Service;

use App\Install\InstallState;
use App\System\Files;
use Symfony\Component\HttpFoundation\Request;

/**
 * The address the workspace is reached at. It is remembered when an admin opens it, so it updates itself after a change of domain.
 * The address in strangers' requests cannot be trusted: on some servers they could insert any they like,
 * and it would then appear as a link in a genuine mail.
 */
final class Address
{
    public function __construct(private readonly InstallState $state) {}

    private function file(): string { return $this->state->paths->data.'/address'; }

    public function remember(Request $r): void
    {
        $url = $r->getSchemeAndHttpHost();
        if ($url !== @file_get_contents($this->file())) {
            Files::put($this->file(), $url);
        }
    }

    public function known(): ?string
    {
        $url = is_file($this->file()) ? trim((string) file_get_contents($this->file())) : '';

        return '' === $url ? null : $url;
    }

    public function url(Request $r): string
    {
        return $this->known() ?? $r->getSchemeAndHttpHost();
    }
}
