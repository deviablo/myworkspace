<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Install\InstallState;

/** The browser crops and sends a JPEG; here it is only checked to really be a small one. Stored outside public/. */
final class Avatars
{
    public const MAX_BYTES = 400 * 1024;
    public const MAX_SIZE = 1024;

    public function __construct(private readonly InstallState $state) {}

    public function path(Member|MailAccount $m): string
    {
        return $this->state->avatarDir().'/'.($m instanceof MailAccount ? 'box-' : '').(int) $m->getId().'.jpg';
    }

    /** @throws \RuntimeException with a key from translations/ */
    public function save(Member|MailAccount $m, string $jpeg): void
    {
        if ('' === $jpeg || \strlen($jpeg) > self::MAX_BYTES) {
            throw new \RuntimeException('image.big');
        }
        $info = @getimagesizefromstring($jpeg);
        if (false === $info || \IMAGETYPE_JPEG !== $info[2] || $info[0] < 16 || $info[1] < 16 || $info[0] > self::MAX_SIZE || $info[1] > self::MAX_SIZE || !str_starts_with($jpeg, "\xFF\xD8")) {
            throw new \RuntimeException('image.bad');
        }
        $dir = $this->state->avatarDir();
        if (!is_dir($dir) && !@mkdir($dir, 0o770, true) && !is_dir($dir)) {
            throw new \RuntimeException('image.failed');
        }
        if (false === @file_put_contents($this->path($m), $jpeg)) {
            throw new \RuntimeException('image.failed');
        }
        @chmod($this->path($m), 0o640);
        $m->setAvatar(bin2hex(random_bytes(4)));
    }

    public function remove(Member|MailAccount $m): void
    {
        @unlink($this->path($m));
        $m->setAvatar(null);
    }
}
