<?php

declare(strict_types=1);

namespace App\Install;

use App\System\Paths;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class InstallState
{
    public readonly Paths $paths;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.environment%')] string $env = 'prod',
    ) {
        $this->paths = Paths::of($projectDir, $env);
    }

    public function isInstalled(): bool { return is_file($this->lockFile()); }
    public function lockFile(): string { return $this->paths->data.'/installed.lock'; }
    public function envFile(): string { return $this->paths->envFile(); }
    public function keyDir(): string { return $this->paths->data.'/keys'; }
    public function backupDir(): string { return $this->paths->data.'/backups'; }
    public function avatarDir(): string { return $this->paths->data.'/avatars'; }
    public function noteImageDir(): string { return $this->paths->data.'/note-images'; }
    public function noteFileDir(): string { return $this->paths->data.'/note-files'; }
    public function uploadDir(): string { return $this->paths->data.'/uploads'; }
    public function projectDir(): string { return $this->projectDir; }

    public function cronSecret(): string
    {
        $f = $this->keyDir().'/cron.secret';
        if (!is_file($f)) {
            if (!is_dir($this->keyDir())) {
                mkdir($this->keyDir(), 0700, true);
            }
            file_put_contents($f, bin2hex(random_bytes(16)));
            chmod($f, 0600);
        }

        return trim((string) file_get_contents($f));
    }

    public function markInstalled(): void
    {
        file_put_contents($this->lockFile(), date(DATE_ATOM));
    }
}
