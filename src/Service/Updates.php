<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Security\NetGuard;
use App\System\Files;
use App\System\Host;
use App\System\Machine;
use App\System\Package;
use App\System\Paths;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Finds, verifies and unpacks new versions. Nothing is ever installed automatically. */
final class Updates
{
    /** Days during which the previous version can be restored */
    public const BACK_DAYS = 30;
    private const PART = 2_097_152;

    /** @var array{project: string, files: string} */
    private readonly array $source;

    /** @param array{project: string, files: string}|null $source only for tests, otherwise config/update.php */
    public function __construct(
        private readonly InstallState $state,
        private readonly EntityManagerInterface $em,
        private readonly Backup $backup,
        private readonly HttpClientInterface $http,
        ?array $source = null,
    ) {
        $this->source = $source ?? require $state->paths->program.'/config/update.php';
    }

    private function paths(): Paths { return $this->state->paths; }
    public function version(): string { return Paths::versionOf($this->paths()->program); }
    public function possible(): bool { return $this->paths()->canSwitch() && is_writable($this->paths()->base.'/versions') && is_writable($this->paths()->web()); }
    public function project(): string { return $this->source['project']; }


    /** Once a day, only if enabled and an address is configured. Nothing is sent along. */
    public function look(\DateTimeImmutable $now): void
    {
        $f = $this->paths()->data.'/hint.json';
        $h = Files::json($f);
        if ('' === $this->source['files'] || !($this->em->find(WorkspaceSettings::class, 1)?->wantsUpdateHint() ?? false) || ($h['at'] ?? 0) > $now->getTimestamp() - 86400) {
            return;
        }
        $new = ['at' => $now->getTimestamp()] + ($h ?? []);
        // Record first: even if the site does not respond, the next request is tomorrow
        Files::putJson($f, $new);
        try {
            $d = json_decode($this->get('version.json', 0, 65535), true);
            if (\is_array($d) && \is_string($d['version'] ?? null) && preg_match('/^[a-z0-9][a-z0-9.-]{0,60}$/iD', $d['version']) && \is_string($d['file'] ?? null) && self::name($d['file']) && \is_int($d['size'] ?? null) && $d['size'] > 0 && $d['size'] <= 300_000_000) {
                Files::putJson($f, ['at' => $now->getTimestamp(), 'version' => $d['version'], 'file' => $d['file'], 'size' => $d['size']]);
            }
        } catch (\Throwable) {
            // Try again tomorrow
        }
    }

    /** @return array{version: string}|null */
    public function hint(): ?array
    {
        $h = Files::json($this->paths()->data.'/hint.json');

        return isset($h['version']) && '' !== $this->version() && version_compare($h['version'], $this->version(), '>') && ($this->em->find(WorkspaceSettings::class, 1)?->wantsUpdateHint() ?? false) ? ['version' => $h['version']] : null;
    }

    private static function name(string $f): bool { return 1 === preg_match('/^[a-z0-9][a-z0-9.-]{0,100}\.zip$/iD', $f); }

    /** GitHub redirects to its storage. Only followed there or within the same address, and always encrypted. */
    public static function follow(string $from, string $to): ?string
    {
        $home = strtolower((string) parse_url($from, \PHP_URL_HOST));
        if (str_starts_with($to, '/') && !str_starts_with($to, '//')) {
            $to = 'https://'.$home.$to;
        }
        $p = parse_url($to);
        $host = \is_array($p) ? strtolower($p['host'] ?? '') : '';

        return \is_array($p) && 'https' === ($p['scheme'] ?? '') && !isset($p['user']) && !isset($p['port']) && ($host === $home || str_ends_with($host, '.githubusercontent.com')) ? $to : null;
    }

    private function get(string $file, int $from, int $to): string
    {
        $url = rtrim($this->source['files'], '/').'/'.$file;
        for ($i = 0; ; ++$i) {
            $host = (string) parse_url($url, \PHP_URL_HOST);
            if ('https' !== parse_url($url, \PHP_URL_SCHEME)) {
                throw new \RuntimeException('update.offline');
            }
            $r = $this->http->request('GET', $url, ['headers' => ['Range' => "bytes=$from-$to", 'User-Agent' => 'My Workspace'], 'timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0, 'resolve' => [$host => NetGuard::publicIp($host)]]);
            if (!\in_array($r->getStatusCode(), [301, 302, 303, 307, 308], true)) {
                break;
            }
            $next = $r->getHeaders(false)['location'][0] ?? '';
            $r->cancel();
            $url = $i < 4 ? self::follow($url, $next) ?? '' : '';
        }
        // Without range support the beginning would arrive again and again
        if (206 !== $r->getStatusCode() && !(200 === $r->getStatusCode() && 0 === $from)) {
            throw new \RuntimeException('update.offline');
        }
        $out = '';
        foreach ($this->http->stream($r) as $c) {
            $out .= $c->getContent();
            if (\strlen($out) > $to - $from + 1) {
                $r->cancel();
                throw new \RuntimeException('update.offline');
            }
        }

        return $out;
    }

    /**
     * One chunk per request. The package is then verified like an uploaded one.
     *
     * @return array{done: bool, part: float, id: string}
     */
    public function fetch(string $id): array
    {
        $h = Files::json($this->paths()->data.'/hint.json');
        if (null === $this->hint() || !isset($h['file'], $h['size'])) {
            throw new \RuntimeException('update.offline');
        }
        $have = $this->backup->receive($id, -1, '');
        if ($have < $h['size']) {
            try {
                $data = $this->get($h['file'], $have, min($have + self::PART, $h['size']) - 1);
            } catch (\Throwable) {
                throw new \RuntimeException('update.offline');
            }
            $have = $this->backup->receive($id, $have, $data);
        }

        return ['done' => $have >= $h['size'], 'part' => round($have / max(1, $h['size']), 2), 'id' => $id];
    }


    /** @return array{version: string, news: array<string, list<string>>} */
    public function inspect(string $upload): array
    {
        $p = $this->package($upload);

        return ['version' => $p->info['version'], 'news' => $p->info['news']];
    }

    private function package(string $upload): Package
    {
        $p = Package::open($this->backup->uploaded($upload));
        $p->check($this->version());

        return $p;
    }

    /**
     * Unpacks next to the running version, then triggers the switch.
     *
     * @param array<string, string> $look
     *
     * @return array{started: bool, part: float}
     */
    public function install(string $upload, ?int $user, array $look): array
    {
        if (!$this->possible()) {
            throw new \RuntimeException('update.not_possible');
        }
        $lock = Files::lock($this->paths()->work().'/unpack.lock', true);
        try {
            if (null !== Machine::job($this->paths())) {
                return ['started' => true, 'part' => 1.0];
            }
            $f = $this->paths()->work().'/unpack.json';
            $p = $this->package($upload);
            $s = Files::json($f);
            $from = ($s['upload'] ?? '') === $upload ? (int) $s['at'] : 0;
            $free = Host::free($this->paths()->data);
            if (0 === $from && null !== $free && $free < 400_000_000) {
                throw new \RuntimeException('system.no_space');
            }
            $next = $p->unpack($this->paths()->base.'/versions', $from, microtime(true) + 6);
            if (null !== $next) {
                Files::putJson($f, ['upload' => $upload, 'at' => $next]);

                return ['started' => false, 'part' => round($next / max(1, $p->files()), 2)];
            }
            @unlink($f);
            Machine::start($this->paths(), 'update', ['target' => $p->info['version'], 'user' => $user, 'look' => $look, 'drop' => $this->backup->uploaded($upload)]);

            return ['started' => true, 'part' => 1.0];
        } finally {
            if (null !== $lock) {
                flock($lock, \LOCK_UN);
            }
        }
    }


    /** @return array{version: string, at: int, until: int}|null */
    public function previous(): ?array
    {
        $p = Files::json($this->paths()->data.'/previous.json');
        if (null === $p || !$this->paths()->canSwitch() || $p['at'] < time() - self::BACK_DAYS * 86400 || !is_file($this->paths()->version((string) $p['version']).'/public/index.php') || null === $this->backup->store->file((string) $p['backup'])) {
            return null;
        }

        return ['version' => (string) $p['version'], 'at' => (int) $p['at'], 'until' => $p['at'] + self::BACK_DAYS * 86400];
    }

    /** @param array<string, string> $look */
    public function back(?int $user, array $look): void
    {
        $p = $this->previous() ?? throw new \RuntimeException('system.no_version');
        $file = (string) $this->backup->store->file((string) (Files::json($this->paths()->data.'/previous.json')['backup'] ?? ''));
        $key = \App\System\Vault::key((string) file_get_contents($file, false, null, 0, 31), $this->backup->store->secret());
        Machine::start($this->paths(), 'back', ['target' => $p['version'], 'source' => $file, 'key' => base64_encode($key), 'user' => $user, 'look' => $look]);
    }

    public function cleanup(float $until): void
    {
        $p = $this->paths();
        if (!$p->canSwitch() || null !== Machine::job($p) || is_file($p->work().'/unpack.json')) {
            return;
        }
        // Not alongside a request that is unpacking; it holds the lock
        $lock = Files::lock($p->work().'/unpack.lock');
        if (null === $lock || is_file($p->work().'/unpack.json')) {
            return;
        }
        $keep = array_filter([$p->current(), $this->version(), $this->previous()['version'] ?? null]);
        $gone = array_filter(array_map(basename(...), glob($p->base.'/versions/*', \GLOB_ONLYDIR) ?: []), fn (string $v) => !\in_array($v, $keep, true)
            // Something newer may be arriving via FTP right now
            && (version_compare($v, $this->version(), '<') || filemtime($p->version($v)) < time() - 7 * 86400));
        foreach ($gone as $v) {
            $used = [];
            foreach ($keep as $k) {
                $used += array_flip(Files::all($p->version($k).'/web', '/build'));
            }
            foreach (Files::all($p->version($v).'/web', '/build') as $f) {
                if (!isset($used[$f])) {
                    @unlink($p->web().$f);
                }
            }
        }
        foreach ([...array_map($p->version(...), $gone), ...(glob($p->base.'/versions/.{new,old}-*', \GLOB_ONLYDIR | \GLOB_BRACE) ?: [])] as $dir) {
            if (!Files::remove($dir, $until)) {
                return;
            }
        }
        foreach (glob($p->data.'/cache/*', \GLOB_ONLYDIR) ?: [] as $dir) {
            // Never the cache in use, even if a package has lost its version number
            if (!\in_array(preg_replace('/^[a-z]+-/', '', basename($dir)), [...$keep, $this->version()], true) && !Files::remove($dir, $until)) {
                return;
            }
        }
    }

    /** Dot on the settings: new version available, or no backup downloaded for a month */
    public function attention(): bool
    {
        return null !== $this->hint() || $this->daysSinceDownload() > 30;
    }

    public function daysSinceDownload(): int
    {
        $ws = $this->em->find(WorkspaceSettings::class, 1);
        $since = $ws?->getBackupDownloadedAt() ?? $ws?->getPresenceSince();

        return null === $since ? 0 : (int) $since->diff(new \DateTimeImmutable())->days;
    }
}
