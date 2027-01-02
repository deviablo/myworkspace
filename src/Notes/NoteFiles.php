<?php

declare(strict_types=1);

namespace App\Notes;

use App\Entity\Note;
use App\Entity\NoteFile;
use App\Install\InstallState;
use App\Mail\Mime;
use App\Service\Full;
use App\System\Files;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class NoteFiles
{
    public const MAX_FILE = 25 * 1024 * 1024;
    private const PER_NOTE = 50;
    /** How long orphaned files are kept: they might still be uploading */
    private const GRACE = 86400;

    public function __construct(private readonly InstallState $state, private readonly EntityManagerInterface $em, private readonly NoteContent $content) {}

    /** @return list<NoteFile> */
    public function of(Note $n): array { return $this->em->getRepository(NoteFile::class)->findBy(['note' => $n], ['id' => 'ASC']); }

    public function path(NoteFile $f): ?string
    {
        $p = $this->dir($f->getNote()).'/'.$f->getKey();

        return is_file($p) ? $p : null;
    }

    /** @throws Full with a key from translations/ */
    public function add(Note $n, UploadedFile $up): NoteFile
    {
        $size = (int) $up->getSize();
        if ($size > self::MAX_FILE) {
            throw new Full('mail.too_big');
        }
        $name = mb_substr(trim(Mime::clean($up->getClientOriginalName())), 0, 200);
        $mime = strtolower($up->getClientMimeType());
        $mime = preg_match('#^[a-z0-9.+-]{1,40}/[a-z0-9.+-]{1,59}$#D', $mime) ? $mime : 'application/octet-stream';

        return $this->content->room($n, $size, function () use ($n): void {
            if ($this->em->getRepository(NoteFile::class)->count(['note' => $n]) >= self::PER_NOTE) {
                throw new Full('note.files_many');
            }
        }, function () use ($n, $up, $name, $mime, $size): NoteFile {
            $key = bin2hex(random_bytes(12));
            $path = $this->dir($n).'/'.$key;
            try {
                Files::dir($this->dir($n));
                $up->move($this->dir($n), $key);
            } catch (\RuntimeException) {
                @unlink($path);
                throw new Full('note.file_failed');
            }
            @chmod($path, 0o600);
            try {
                $f = new NoteFile($n, $key, '' !== $name ? $name : 'file', $mime, $size);
                $this->em->persist($f);
                $this->em->flush();
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }

            return $f;
        });
    }

    public function remove(NoteFile $f): void
    {
        $path = $this->dir($f->getNote()).'/'.$f->getKey();
        $dir = \dirname($path);
        $this->em->remove($f);
        $this->em->flush();
        @unlink($path);
        @rmdir($dir);
    }

    public function clear(Note $n): void { self::wipe($this->dir($n)); }

    /**
     * @return int folders and files removed
     */
    public function sweep(): int
    {
        $gone = 0;
        $keys = array_flip($this->em->createQuery('SELECT f.fileKey FROM '.NoteFile::class.' f')->getSingleColumnResult());
        $notes = array_flip($this->em->createQuery('SELECT n.id FROM '.Note::class.' n')->getSingleColumnResult());
        $old = static fn (string $p): bool => (int) @filemtime($p) < time() - self::GRACE;
        foreach ([$this->state->noteFileDir(), $this->state->noteImageDir()] as $base) {
            foreach (glob($base.'/*', \GLOB_ONLYDIR) ?: [] as $dir) {
                if (ctype_digit($id = basename($dir)) && !isset($notes[(int) $id]) && $old($dir)) {
                    self::wipe($dir);
                    ++$gone;
                }
            }
        }
        foreach (glob($this->state->noteFileDir().'/*/*') ?: [] as $f) {
            if ($old($f) && !isset($keys[basename($f)])) {
                @unlink($f);
                @rmdir(\dirname($f));
                ++$gone;
            }
        }

        return $gone;
    }

    private function dir(Note $n): string { return $this->state->noteFileDir().'/'.(int) $n->getId(); }

    private static function wipe(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
