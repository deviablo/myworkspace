<?php

declare(strict_types=1);

namespace App\Service;

use App\Install\InstallState;
use App\Security\Crypto;
use App\System\Backups;
use App\System\Database;
use App\System\Dump;
use App\System\Files;
use App\System\Host;
use App\System\Machine;
use App\System\Restore;
use App\System\Vault;
use Doctrine\DBAL\Connection;

/** Works in small steps over several requests; the state is kept in data/work. */
final class Backup
{
    private const STALE = 86400;
    /** Upload chunk size; some hosts do not allow more */
    public const CHUNK = 1_048_576;

    public readonly Backups $store;

    public function __construct(private readonly InstallState $state, private readonly Connection $connection)
    {
        $this->store = new Backups($state->paths);
    }

    private function db(): Database { return new Database(Database::url($this->connection), $this->state->paths->program); }
    private function file(string $task): string { return $this->state->paths->work().'/'.$task.'.json'; }


    public function due(\DateTimeImmutable $now): bool
    {
        if (null !== Machine::job($this->state->paths)) {
            return false;
        }
        if (is_file($this->file('night'))) {
            return true;
        }
        if ((int) $now->format('G') < 2 || ($this->failed()['at'] ?? 0) > $now->getTimestamp() - 3600) {
            return false;
        }
        foreach ($this->store->list() as $b) {
            if ('night' === $b['kind']) {
                return (new \DateTimeImmutable($b['at']))->setTimezone($now->getTimezone())->format('Y-m-d') !== $now->format('Y-m-d');
            }
        }

        return true;
    }

    /** @return bool finished */
    public function night(float $until): bool
    {
        $lock = Files::lock($this->state->paths->work().'/night.lock');
        if (null === $lock) {
            return false;
        }
        $f = $this->file('night');
        try {
            $s = Files::json($f);
            if (null === $s) {
                if (!$this->store->room()) {
                    throw new \RuntimeException('system.no_space');
                }
                $s = ['s' => (new Dump($this->db(), $this->state->paths))->start($this->store->name('night').'.part', Vault::header(Vault::SERVER)), 'check' => null];
            }
            $key = Vault::key((string) file_get_contents($s['s']['file'], false, null, 0, 31), $this->store->secret());
            if (!$this->write($s, $key, $until)) {
                Files::putJson($f, $s);

                return false;
            }
            $file = $s['s']['file'];
            rename($file, substr($file, 0, -5)) || throw new \RuntimeException('system.no_write');
            @unlink($f);
            @unlink($this->file('failed'));
            $this->store->prune(array_filter([Files::json($this->state->paths->data.'/previous.json')['backup'] ?? null]));

            return true;
        } catch (\Throwable $e) {
            $part = $s['s']['file'] ?? null;
            if (null !== $part) {
                @unlink($part);
            }
            @unlink($f);
            Files::putJson($this->file('failed'), ['at' => time(), 'why' => str_starts_with($e->getMessage(), 'system.') ? $e->getMessage() : 'system.failed']);

            return false;
        } finally {
            flock($lock, \LOCK_UN);
        }
    }

    /** @return array{at: int, why: string}|null */
    public function failed(): ?array
    {
        $f = Files::json($this->file('failed'));

        return null === $f ? null : ['at' => (int) $f['at'], 'why' => (string) $f['why']];
    }

    /**
     * Writes, then reads everything once: only what can be read is a backup.
     *
     * @param array<string, mixed> $s
     */
    private function write(array &$s, string $key, float $until): bool
    {
        if (null === $s['check']) {
            if (!(new Dump($this->db(), $this->state->paths))->step($s['s'], $key, $until)) {
                return false;
            }
            $s['check'] = (new Restore(null, $this->state->paths))->start($s['s']['file']);
        }

        return (new Restore(null, $this->state->paths))->check($s['check'], $key, $until);
    }


    public function export(#[\SensitiveParameter] string $password): string
    {
        if (mb_strlen($password) < 12) {
            throw new \RuntimeException('backup.short_password');
        }
        if (!$this->store->room()) {
            throw new \RuntimeException('system.no_space');
        }
        $this->drop('export');
        $id = bin2hex(random_bytes(16));
        $file = Files::dir($this->state->paths->work()).'/export-'.$id.'.wsb';
        $head = Vault::header(Vault::PASSWORD);
        Files::putJson($this->file('export'), ['id' => $id, 'key' => Crypto::encrypt(Vault::key($head, $password)), 's' => (new Dump($this->db(), $this->state->paths))->start($file, $head), 'check' => null, 'done' => false]);

        return $id;
    }

    /** @return array{done: bool, id: string} */
    public function exportStep(float $until): array
    {
        $lock = Files::lock($this->state->paths->work().'/export.lock', true);
        try {
            $s = Files::json($this->file('export')) ?? throw new \RuntimeException('backup.missing');
            if (!$s['done']) {
                $s['done'] = $this->write($s, Crypto::decrypt($s['key']), $until);
                if ($s['done']) {
                    unset($s['key']);
                }
                Files::putJson($this->file('export'), $s);
            }

            return ['done' => $s['done'], 'id' => $s['id']];
        } catch (\Throwable $e) {
            $this->drop('export');
            throw $e;
        } finally {
            if (null !== $lock) {
                flock($lock, \LOCK_UN);
            }
        }
    }

    public function exported(string $id): ?string
    {
        $s = Files::json($this->file('export'));

        return null !== $s && $s['done'] && hash_equals($s['id'], $id) && is_file($s['s']['file']) ? $s['s']['file'] : null;
    }


    /**
     * Appends a chunk. If one arrives twice or too early, the response says where to continue.
     *
     * @return int bytes received so far
     */
    public function receive(string $id, int $at, string $data): int
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || \strlen($data) > 2 * self::CHUNK) {
            throw new \RuntimeException('system.failed');
        }
        $f = Files::dir($this->state->paths->work()).'/upload-'.$id;
        clearstatcache(true, $f);
        $have = is_file($f) ? (int) filesize($f) : 0;
        if ($at !== $have || '' === $data) {
            return $have;
        }
        if (0 === $have) {
            foreach (glob($this->state->paths->work().'/upload-*') ?: [] as $old) {
                @unlink($old);
            }
        }
        $free = Host::free($this->state->paths->work());
        if (null !== $free && $free < 50_000_000 + \strlen($data)) {
            throw new \RuntimeException('system.no_space');
        }
        $h = @fopen($f, 'cb') ?: throw new \RuntimeException('system.no_write');
        try {
            // After an interruption the same chunk can arrive twice at once: one after the other, and each only in its place
            flock($h, \LOCK_EX);
            $now = (int) (fstat($h) ?: ['size' => 0])['size'];
            if ($now !== $at) {
                return $now;
            }
            fseek($h, $at);
            $n = @fwrite($h, $data);
            fflush($h);
        } finally {
            fclose($h);
        }
        @chmod($f, 0600);
        if (\strlen($data) !== $n) {
            @unlink($f);
            throw new \RuntimeException('system.no_space');
        }

        return $at + $n;
    }

    public function uploaded(string $id): string
    {
        $f = $this->state->paths->work().'/upload-'.$id;

        return preg_match('/^[a-f0-9]{32}$/D', $id) && is_file($f) ? $f : throw new \RuntimeException('backup.missing');
    }


    /** Returns an ID for the selection: only exactly what this person checked is restored. */
    public function choose(?string $id, ?string $upload, #[\SensitiveParameter] string $password = ''): string
    {
        $file = null !== $upload ? $this->uploaded($upload) : ($this->store->file((string) $id) ?? throw new \RuntimeException('backup.missing'));
        $head = (string) file_get_contents($file, false, null, 0, 31);
        try {
            $mine = Vault::SERVER === Vault::kind($file);
            if (!$mine && '' === $password) {
                throw new \RuntimeException('backup.wrong_password');
            }
            $key = Vault::key($head, $mine ? $this->store->secret() : $password);
        } catch (\InvalidArgumentException) {
            throw new \RuntimeException('backup.unreadable');
        }
        $pick = bin2hex(random_bytes(16));
        Files::putJson($this->file('restore'), ['pick' => $pick, 'key' => Crypto::encrypt($key), 's' => (new Restore(null, $this->state->paths))->start($file), 'upload' => null !== $upload, 'done' => false]);

        return $pick;
    }

    /** @return array{done: bool, part: float, created?: string, version?: string} */
    public function chooseStep(float $until): array
    {
        $s = Files::json($this->file('restore')) ?? throw new \RuntimeException('backup.missing');
        try {
            if (!$s['done']) {
                $s['done'] = (new Restore(null, $this->state->paths))->check($s['s'], Crypto::decrypt($s['key']), $until);
                if (null !== $s['s']['manifest'] && !Restore::fits($s['s']['manifest'], $this->state->paths->program)) {
                    throw new \RuntimeException('backup.newer');
                }
                Files::putJson($this->file('restore'), $s);
            }
        } catch (\Throwable $e) {
            @unlink($this->file('restore'));
            throw $e;
        }

        return ['done' => $s['done'], 'part' => $s['s']['size'] > 0 ? round($s['s']['offset'] / $s['s']['size'], 2) : 0.0] + ($s['done'] ? ['created' => $s['s']['manifest']['created'], 'version' => $s['s']['manifest']['version']] : []);
    }

    /**
     * From here the machine takes over, which finishes or rolls back even after an interruption.
     *
     * @param array<string, string> $look
     */
    public function restore(string $pick, ?int $user, array $look): void
    {
        $s = Files::json($this->file('restore'));
        if (null === $s || !$s['done'] || !hash_equals($s['pick'], $pick) || !is_file($s['s']['file']) || filesize($s['s']['file']) !== $s['s']['size']) {
            throw new \RuntimeException('backup.missing');
        }
        Machine::start($this->state->paths, 'restore', ['source' => $s['s']['file'], 'key' => base64_encode(Crypto::decrypt($s['key'])), 'drop' => $s['upload'] ? $s['s']['file'] : null, 'user' => $user, 'look' => $look]);
        @unlink($this->file('restore'));
    }


    private function drop(string $task): void
    {
        @unlink($this->file($task));
        foreach (glob($this->state->paths->work().'/'.$task.'-*') ?: [] as $f) {
            @unlink($f);
        }
    }

    public function cleanup(): void
    {
        if (null !== Machine::job($this->state->paths)) {
            return;
        }
        $this->store->tidy(Files::json($this->file('night'))['s']['file'] ?? null);
        foreach (['export', 'upload'] as $task) {
            foreach (glob($this->state->paths->work().'/'.$task.'-*') ?: [] as $f) {
                if (filemtime($f) < time() - self::STALE) {
                    @unlink($f);
                    @unlink($this->file('export' === $task ? 'export' : 'restore'));
                }
            }
        }
    }
}
