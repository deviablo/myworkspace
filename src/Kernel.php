<?php

declare(strict_types=1);

namespace App;

use App\Security\Crypto;
use App\System\Paths;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        parent::boot();
        date_default_timezone_set('Europe/Berlin');
        Crypto::configure($this->paths()->keys().'/app.key');
    }

    public function version(): string
    {
        return Paths::versionOf($this->getProjectDir());
    }

    private function paths(): Paths { return Paths::of($this->getProjectDir(), $this->environment); }

    /** Each version gets its own cache: nobody has to delete var/cache after an update */
    public function getCacheDir(): string
    {
        return $this->paths()->canSwitch() ? $this->paths()->data.'/cache/'.$this->environment.'-'.$this->version() : parent::getCacheDir();
    }

    public function getLogDir(): string { return $this->paths()->canSwitch() ? $this->paths()->data.'/log' : parent::getLogDir(); }
    public function getShareDir(): ?string { return $this->paths()->canSwitch() ? $this->getCacheDir() : parent::getShareDir(); }
}
