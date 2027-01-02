<?php

declare(strict_types=1);

namespace App\System;

/**
 * Update, way back and restore: a fixed sequence of steps whose progress is kept in data/work/job.json.
 *
 * - Every request continues for a few seconds, no matter whose: admin, waiting colleagues or cron job. If the admin closes the
 *   browser, it still runs to the end. From outside one can only advance what an admin confirmed, never start anything.
 * - Before the first change the current state is backed up and the backup read through once completely.
 * - If something fails after that, the same machine restores the old state and keeps trying until it succeeds.
 * - Steps of the new version (engine) run in its program. If that crashes, the old one takes over again on the next request.
 */
final class Machine
{
    /** These steps need the running program (Symfony), not just the database */
    public const KERNEL = ['warm', 'migrate', 'check'];
    private const TOUCHED = ['load', 'migrate', 'switch', 'check', 'finish'];
    private const PLAN = [
        'update' => ['warm', 'settle', 'backup', 'verify', 'publish', 'migrate', 'switch', 'check', 'finish'],
        // Files uploaded by hand: the new version is already in place
        'files' => ['settle', 'backup', 'verify', 'publish', 'migrate', 'switch', 'check', 'finish'],
        'back' => ['settle', 'backup', 'verify', 'load', 'publish', 'switch', 'check', 'finish'],
        'restore' => ['settle', 'backup', 'verify', 'load', 'migrate', 'check', 'finish'],
    ];

    /** How often a request may die at the same point */
    private const STUCK = 20;

    /** Seconds to let requests in progress finish */
    public static int $wait = 2;

    /** @param (\Closure(string): void)|null $kernel runs warm, migrate and check inside the program */
    public function __construct(private readonly Paths $paths, #[\SensitiveParameter] private readonly string $url, private readonly ?\Closure $kernel = null) {}

    public static function file(Paths $p): string { return $p->work().'/job.json'; }

    /** @return array<string, mixed>|null */
    public static function job(Paths $p): ?array { return Files::json(self::file($p)); }

    public static function paused(Paths $p): bool
    {
        $j = self::job($p);

        return null !== $j && !\in_array($j['step'], ['warm'], true);
    }

    /**
     * Only from verified requests of an admin, from the setup assistant or after new files were uploaded.
     *
     * @param 'update'|'files'|'back'|'restore' $kind
     * @param array<string, mixed>              $x    target: version afterwards; source, key: backup to load; look: colour and icon of the waiting page
     */
    public static function start(Paths $p, string $kind, array $x): void
    {
        $lock = Files::lock($p->work().'/job.lock') ?? throw new \RuntimeException('system.busy');
        try {
            if (null !== self::job($p)) {
                throw new \RuntimeException('system.busy');
            }
            $home = $x['home'] ?? Paths::versionOf($p->program);
            Files::putJson(self::file($p), $x + ['kind' => $kind, 'home' => $home, 'target' => $home, 'step' => self::PLAN[$kind][0], 'engine' => 'warm' === self::PLAN[$kind][0] ? $x['target'] : $home, 'tries' => 0,
                'touched' => false, 'switched' => false, 'safety' => null, 's' => null, 'error' => null, 'started' => time(), 'user' => null, 'look' => null]);
        } finally {
            flock($lock, \LOCK_UN);
        }
    }

    /**
     * @param bool $died the other version started its step and crashed
     *
     * @return array{active: bool, old: bool, step: string, at: int, of: int, part: float, failed: bool}
     */
    public function tick(float $until, bool $died = false): array
    {
        $lock = Files::lock($this->paths->work().'/job.lock');
        if (null === $lock) {
            usleep(300_000);
            // This version did nothing; otherwise the entry point would think it had crashed next time
            @unlink($this->paths->work().'/engine-started');

            return self::status($this->paths);
        }
        try {
            do {
                $j = self::job($this->paths);
                if ($died && null !== $j && null === $j['error'] && $j['engine'] !== $j['home']) {
                    $j = $this->failed($j, 'system.crashed');
                    Files::putJson(self::file($this->paths), $j);
                }
                if (null === $j || $j['engine'] !== Paths::versionOf($this->paths->program)) {
                    break;
                }
                $j = $this->once($j, $until);
                try {
                    null === $j ? @unlink(self::file($this->paths)) : Files::putJson(self::file($this->paths), $j);
                } catch (\RuntimeException $e) {
                    if (null === $j || null !== $j['error'] || !$this->clear($j)) {
                        throw $e;
                    }
                    // The backup filled the last of the space: remove it, which also makes room to save the progress
                    $j = $this->failed($j, 'system.no_space');
                    Files::putJson(self::file($this->paths), $j);
                }
                clearstatcache();
            } while (null !== $j && microtime(true) < $until && !\in_array($j['step'], self::KERNEL, true));
        } finally {
            flock($lock, \LOCK_UN);
        }

        return self::status($this->paths);
    }

    /** @return array{active: bool, old: bool, step: string, at: int, of: int, part: float, failed: bool} */
    public static function status(Paths $p): array
    {
        $j = self::job($p);
        if (null === $j) {
            return ['active' => false, 'old' => false, 'step' => '', 'at' => 0, 'of' => 0, 'part' => 1.0, 'failed' => false];
        }
        $plan = self::PLAN[$j['kind']] ?? [];
        $at = array_search($j['step'], $plan, true);
        $s = $j['s'] ?? [];

        return ['active' => true, 'old' => \in_array($j['kind'], ['restore', 'back'], true), 'step' => $j['step'], 'at' => false === $at ? 0 : $at, 'of' => \count($plan), 'part' => empty($s['size']) ? 0.0 : min(1.0, round($s['offset'] / $s['size'], 2)), 'failed' => null !== $j['error']];
    }

    /**
     * @param array<string, mixed> $j
     *
     * @return array<string, mixed>|null progress afterwards; null when everything is done
     */
    private function once(array $j, float $until): ?array
    {
        $step = $j['step'];
        // Record it first: if the request dies in this step, the next one knows
        if (\in_array($step, self::TOUCHED, true)) {
            $j['touched'] = true;
        }
        if (\in_array($step, self::KERNEL, true)) {
            if ($j['tries'] > 0 && null === $j['error']) {
                return $this->failed($j, 'system.crashed');
            }
            ++$j['tries'];
            Files::putJson(self::file($this->paths), $j);
        }
        // The same when loading a backup: go back to the old state instead of getting stuck
        if ('load' === $step && null === $j['error']) {
            $at = ($j['s']['phase'] ?? '').($j['s']['offset'] ?? '');
            // Before loading, the first phase only cleans up, which may take a while
            $j['tries'] = $at === ($j['at'] ?? null) && 'check' !== ($j['s']['phase'] ?? 'check') ? $j['tries'] + 1 : 0;
            $j['at'] = $at;
            if ($j['tries'] > self::STUCK) {
                return $this->failed($j, 'system.failed');
            }
            Files::putJson(self::file($this->paths), $j);
        }
        try {
            $done = match ($step) {
                'warm', 'migrate', 'check' => $this->kernel($step),
                'settle' => $this->settle($j),
                'backup' => $this->backup($j, $until),
                'verify' => $this->verify($j, $until),
                'publish' => $this->publish($j['target'], $until),
                'load' => $this->load($j, (string) $j['source'], (string) base64_decode((string) $j['key'], true), false, $until),
                'switch' => $this->switch($j, $j['target']),
                'finish' => $this->finish($j),
                'undo' => $this->load($j, (string) $j['safety'], $this->safetyKey((string) $j['safety']), true, $until),
                'unswitch' => $this->switch($j, $j['home']),
                'unpublish' => $this->publish($j['home'], $until),
                'report' => $this->finish($j),
                default => throw new \LogicException($step),
            };
        } catch (\Throwable $e) {
            $this->clear($j);

            return $this->failed($j, $e instanceof \RuntimeException && preg_match('/^[a-z]+\.[a-z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'system.failed', $e);
        }
        if (!$done) {
            return $j;
        }
        if (\in_array($step, ['finish', 'report'], true)) {
            return null;
        }
        $plan = null === $j['error'] ? self::PLAN[$j['kind']] : $this->rollback($j);
        $next = $plan[(int) array_search($step, $plan, true) + 1];
        $j = ['step' => $next, 'engine' => null === $j['error'] && \in_array($next, self::KERNEL, true) ? $j['target'] : $j['home'], 'tries' => 0, 's' => null] + $j;

        return $j;
    }

    /**
     * @param array<string, mixed> $j
     *
     * @return list<string>
     */
    private function rollback(array $j): array
    {
        return array_values(array_filter([$j['touched'] && null !== $j['safety'] ? 'undo' : '', $j['switched'] || 'files' === $j['kind'] && $j['home'] !== $j['target'] ? 'unswitch' : '', $j['home'] !== $j['target'] ? 'unpublish' : '', 'report']));
    }

    /**
     * Removes the partial backup before anything is saved.
     *
     * @param array<string, mixed> $j
     */
    private function clear(array $j): bool
    {
        $f = $j['made'] ?? $j['s']['file'] ?? '';

        return null === $j['error'] && \in_array($j['step'], ['backup', 'verify'], true) && \is_string($f) && str_ends_with($f, '.part') && @unlink($f);
    }

    /**
     * @param array<string, mixed> $j
     *
     * @return array<string, mixed>
     */
    private function failed(array $j, string $why, ?\Throwable $e = null): array
    {
        $this->log($j['step'].': '.$why.(null === $e ? '' : ' '.$e::class.' '.$e->getMessage().' '.$e->getFile().':'.$e->getLine()));
        if (null !== $j['error']) {
            // The way back never gives up: same step, next request
            ++$j['tries'];

            return $j;
        }
        $j['error'] = $why;
        // Even if the crashed version could no longer record it
        $j['touched'] = $j['touched'] || \in_array($j['step'], self::TOUCHED, true);

        return ['step' => $this->rollback($j)[0], 'engine' => $j['home'], 'tries' => 0, 's' => null] + $j;
    }


    private function kernel(string $step): bool
    {
        ($this->kernel ?? throw new \LogicException())($step);

        return true;
    }

    /**
     * Lets running requests and the cron job finish.
     *
     * @param array<string, mixed> $j
     */
    private function settle(array &$j): bool
    {
        $j['paused'] ??= time();
        if (time() < $j['paused'] + self::$wait) {
            Files::putJson(self::file($this->paths), $j);
            sleep(self::$wait);
        }
        $db = $this->db();
        $free = '1' === ($db->rows('SELECT GET_LOCK(?, 3)', [$this->paths->cronLock()])[0][0] ?? null);
        if ($free) {
            $db->rows('SELECT RELEASE_LOCK(?)', [$this->paths->cronLock()]);
        }

        // After a minute nothing that still matters is pending
        return $free || time() > $j['paused'] + 60;
    }

    /** @param array<string, mixed> $j */
    private function backup(array &$j, float $until): bool
    {
        $b = new Backups($this->paths);
        if (null === $j['s'] && !$b->room()) {
            throw new \RuntimeException('system.no_space');
        }
        $d = new Dump($this->db(), $this->paths);
        if (null === $j['s']) {
            $file = $b->name('update' === $j['kind'] || 'files' === $j['kind'] ? 'update' : 'safety');
            $j['s'] = $d->start($file.'.part', Vault::header(Vault::SERVER), true);
            $j['safety'] = null;
        }
        if (!$d->step($j['s'], $this->safetyKey($j['s']['file']), $until)) {
            return false;
        }
        $j['made'] = $j['s']['file'];

        return true;
    }

    /** @param array<string, mixed> $j */
    private function verify(array &$j, float $until): bool
    {
        $to = substr($j['made'], 0, -5);
        if (!is_file($j['made']) && is_file($to)) {
            // Renamed last time, but not recorded any more
            $j['safety'] = $to;

            return true;
        }
        $r = new Restore(null, $this->paths);
        $j['s'] ??= $r->start($j['made']);
        if (!$r->check($j['s'], $this->safetyKey($j['made']), $until)) {
            return false;
        }
        rename($j['made'], $to) || throw new \RuntimeException('system.no_write');
        $j['safety'] = $to;

        return true;
    }

    private function safetyKey(string $file): string
    {
        return Vault::key((string) file_get_contents($file, false, null, 0, 31), (new Backups($this->paths))->secret());
    }

    /** @param array<string, mixed> $j */
    private function load(array &$j, string $file, string $key, bool $sessions, float $until): bool
    {
        $r = new Restore($this->db(), $this->paths);
        if (null === $j['s']) {
            $j['s'] = $r->start($file, $sessions);
        }

        return $r->load($j['s'], $key, $until);
    }

    /** Old files stay so that open windows keep working */
    private function publish(string $version, float $until): bool
    {
        if (!$this->paths->canSwitch()) {
            return true;
        }

        $v = $this->paths->version($version);
        $outer = $this->paths->outer();

        return Web::publish($v.'/web', $this->paths->web(), $until) && (null === $outer || !is_dir($v.'/root') || Web::publish($v.'/root', $outer, $until));
    }

    /** @param array<string, mixed> $j */
    private function switch(array &$j, string $version): bool
    {
        if ($this->paths->canSwitch()) {
            if (!is_dir($this->paths->version($version))) {
                throw new \RuntimeException('system.no_version');
            }
            $j['switched'] = $version !== $j['home'];
            Files::putJson(self::file($this->paths), $j);
            Files::put($this->paths->base.'/current', $version."\n", 0644);
        }

        return true;
    }

    /** @param array<string, mixed> $j */
    private function finish(array $j): bool
    {
        $ok = null === $j['error'];
        $p = $this->paths;
        if ($ok && $p->canSwitch()) {
            Files::put($p->data.'/version', $j['target']."\n");
            if (\in_array($j['kind'], ['update', 'files'], true) && $j['home'] !== $j['target']) {
                Files::putJson($p->data.'/previous.json', ['version' => $j['home'], 'backup' => basename((string) $j['safety'], '.wsb'), 'at' => time()]);
            } elseif ('back' === $j['kind']) {
                @unlink($p->data.'/previous.json');
            }
        } elseif (!$ok && 'files' === $j['kind']) {
            // Do not retry right away, only once different files are there
            Files::put($p->data.'/refused', Gate::mark($p, $j['target'])."\n");
        }
        Files::putJson($p->data.'/result.json', ['ok' => $ok, 'kind' => $j['kind'], 'version' => $ok ? $j['target'] : $j['home'], 'error' => $j['error'], 'at' => time(), 'user' => $j['user']]);
        if (\is_string($j['drop'] ?? null) && str_starts_with($j['drop'], $p->work().'/')) {
            Files::remove($j['drop']);
        }

        return true;
    }

    private function db(): Database
    {
        // Together both versions know all tables
        return $this->db ??= new Database($this->url, ...$this->paths->programs());
    }

    private ?Database $db = null;

    private function log(string $line): void
    {
        Files::dir($this->paths->data.'/log');
        @file_put_contents($this->paths->data.'/log/system.log', date(\DATE_ATOM).' '.str_replace(["\r", "\n"], ' ', $line)."\n", \FILE_APPEND);
    }
}
