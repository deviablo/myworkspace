<?php

declare(strict_types=1);

namespace App\Session;

use App\Install\InstallState;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Sessions live in the database (needed for "sign out everywhere").
 * Before installation there is no database yet, so files are used.
 * An unknown ID is not adopted: PHP asks through validateId() and then issues a new one.
 */
final class WorkspaceSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    private ?\SessionHandlerInterface $inner = null;
    /**
     * Already read during validation: ID and content
     * @var array{string, string|false}|null
     */
    private ?array $ahead = null;

    public function __construct(private readonly InstallState $state, private readonly Connection $db)
    {
        if (!$state->isInstalled()) {
            $this->inner = new NativeFileSessionHandler($state->paths->data.'/sessions');
        }
    }

    private function inner(): \SessionHandlerInterface
    {
        if (null === $this->inner) {
            $pdo = $this->db->getNativeConnection();
            $this->inner = new PdoSessionHandler($pdo instanceof \PDO ? $pdo : throw new \RuntimeException('PDO erwartet'), ['db_table' => 'sessions', 'lock_mode' => PdoSessionHandler::LOCK_ADVISORY]);
        }

        return $this->inner;
    }

    public function open(string $path, string $name): bool { return $this->inner()->open($path, $name); }
    public function close(): bool { return $this->inner()->close(); }
    public function validateId(string $id): bool
    {
        $this->ahead = null;
        $this->ahead = [$id, $this->read($id)];

        // If reading fails the ID is kept, otherwise a glitch would sign people out
        return '' !== $this->ahead[1];
    }
    public function updateTimestamp(string $id, string $data): bool
    {
        $h = $this->inner();

        return $h instanceof \SessionUpdateTimestampHandlerInterface ? $h->updateTimestamp($id, $data) : $h->write($id, $data);
    }
    public function read(string $id): string|false
    {
        [$known, $data] = $this->ahead ?? ['', ''];
        $this->ahead = null;
        if ($known === $id) {
            return $data;
        }
        $data = $this->inner()->read($id);
        // Just installed: the wizard's session is still in a file and moves over once
        if ('' === $data && $this->inner instanceof PdoSessionHandler && preg_match('/^[a-zA-Z0-9,-]{20,128}$/D', $id) && is_file($f = $this->state->paths->data.'/sessions/sess_'.$id)) {
            $data = filemtime($f) > time() - 600 ? (string) file_get_contents($f) : '';
            @unlink($f);
        }

        return $data;
    }
    public function write(string $id, string $data): bool { return $this->inner()->write($id, $data); }
    public function destroy(string $id): bool { return $this->inner()->destroy($id); }
    public function gc(int $max_lifetime): int|false { return $this->inner()->gc($max_lifetime); }
}
