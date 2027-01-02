<?php

declare(strict_types=1);

namespace App\Notes;

use App\Entity\Note;
use App\Install\InstallState;
use App\Service\Full;
use App\Service\Quota;
use App\Service\TextLook;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Allows only the toolbar's formatting plus the note's own images. Images are stored outside public/ and only people who can see the note can fetch them. */
final class NoteContent
{
    public const MAX_IMAGE = 8 * 1024 * 1024;
    private const TYPES = [\IMAGETYPE_JPEG => 'jpg', \IMAGETYPE_PNG => 'png', \IMAGETYPE_GIF => 'gif', \IMAGETYPE_WEBP => 'webp'];
    public const MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    private HtmlSanitizer $sanitizer;

    private const PER_NOTE = 100;
    private const PER_PERSON = 500 * 1024 * 1024;

    public function __construct(private readonly InstallState $state, private readonly EntityManagerInterface $em, private readonly Quota $quota)
    {
        $cfg = (new HtmlSanitizerConfig())
            ->allowLinkSchemes(['https', 'http', 'mailto'])->allowRelativeLinks()
            ->allowRelativeMedias()->allowMediaSchemes([])
            ->withMaxInputLength(4 * Note::MAX_BODY + 1);
        foreach (['p', 'br', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'table', 'thead', 'tbody', 'tr', 'colgroup', 'col'] as $el) {
            $cfg = $cfg->allowElement($el);
        }
        $cfg = $cfg->allowElement('a', ['href'])->allowElement('img', ['src', 'alt'])->allowElement('span', ['data-color'])
            ->allowElement('th', ['colspan', 'rowspan'])->allowElement('td', ['colspan', 'rowspan'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')->forceAttribute('a', 'target', '_blank');
        $this->sanitizer = new HtmlSanitizer($cfg);
    }

    /** Images only from this note, links without a host only to other notes (/notes/42) */
    public function clean(string $html, Note $n): string
    {
        $clean = TextLook::keep($this->sanitizer->sanitize($html));
        $clean = (string) preg_replace_callback('#(<a\b[^>]*?)\shref="([^"]*)"#i', static function (array $m): string {
            return preg_match('#^(https?:|mailto:|/notes/[1-9]\d{0,17}$)#Di', html_entity_decode($m[2])) ? $m[0] : $m[1];
        }, $clean);
        $own = '#^/api/notes/'.(int) $n->getId().'/images/[a-f0-9]{24}\.(jpg|png|gif|webp)$#';

        return (string) preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use ($own): string {
            return preg_match('#\ssrc="([^"]*)"#', $m[0], $s) && preg_match($own, html_entity_decode($s[1])) ? $m[0] : '';
        }, $clean);
    }

    public static function html(string $body): string
    {
        if ('' === $body || str_starts_with(ltrim($body), '<')) {
            return $body;
        }

        return implode('', array_map(static fn ($l) => '<p>'.htmlspecialchars($l, \ENT_QUOTES).'</p>', preg_split('/\R/', $body) ?: []));
    }

    public static function text(string $body): string
    {
        $t = (string) preg_replace('#<(/p|/pre|br|/h[23]|/li|/td|/th|/tr)\b[^>]*>#i', ' ', self::html($body));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($t), \ENT_QUOTES | \ENT_HTML5)));
    }

    public function dir(Note $n): string
    {
        return $this->state->noteImageDir().'/'.(int) $n->getId();
    }

    /**
     * @return string URL of the stored image
     *
     * @throws \RuntimeException with a key from translations/, Full if the space is used up
     */
    public function saveImage(Note $n, string $bytes): string
    {
        if ('' === $bytes || \strlen($bytes) > self::MAX_IMAGE) {
            throw new \RuntimeException('note.image_big');
        }
        $info = @getimagesizefromstring($bytes);
        $ext = false !== $info ? (self::TYPES[$info[2]] ?? null) : null;
        if (null === $ext || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000) {
            throw new \RuntimeException('note.image_bad');
        }
        return $this->room($n, \strlen($bytes), function () use ($n): void {
            if (\count(glob($this->dir($n).'/*') ?: []) >= self::PER_NOTE) {
                throw new Full('note.images_many');
            }
        }, fn (): string => $this->write($n, $bytes, $ext));
    }

    /**
     * Images and files count together, and towards the note's owner, even if someone else is writing in it.
     *
     * @template T
     *
     * @param \Closure(): void $check throws Full if nothing more fits into this note
     * @param \Closure(): T    $store
     *
     * @throws Full
     *
     * @return T
     */
    public function room(Note $n, int $add, \Closure $check, \Closure $store): mixed
    {
        $owner = $n->getOwner();

        return $this->quota->store('notes-'.$owner->getId(), $add, function () use ($owner, $check): array {
            $check();
            $sizes = [];
            foreach ($this->em->createQuery('SELECT n.id FROM '.Note::class.' n WHERE n.owner = :m')->setParameter('m', $owner)->getSingleColumnResult() as $id) {
                foreach ([$this->state->noteImageDir(), $this->state->noteFileDir()] as $base) {
                    foreach (glob($base.'/'.$id.'/*') ?: [] as $f) {
                        $sizes[] = (int) @filesize($f);
                    }
                }
            }

            return $sizes;
        }, self::PER_PERSON, \PHP_INT_MAX, 'note.images_full', $store);
    }

    private function write(Note $n, string $bytes, string $ext): string
    {
        $dir = $this->dir($n);
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException('note.image_failed');
        }
        $name = bin2hex(random_bytes(12)).'.'.$ext;
        if (false === @file_put_contents($dir.'/'.$name, $bytes)) {
            throw new \RuntimeException('note.image_failed');
        }
        @chmod($dir.'/'.$name, 0o600);

        return '/api/notes/'.(int) $n->getId().'/images/'.$name;
    }

    public function adopt(string $html, Note $from, Note $to): string
    {
        $done = [];
        $html = (string) preg_replace_callback('#/api/notes/'.(int) $from->getId().'/images/([a-f0-9]{24}\.(?:jpg|png|gif|webp))#', function (array $m) use ($from, $to, &$done): string {
            $path = $this->imagePath($from, $m[1]);

            return null === $path ? $m[0] : $done[$m[1]] ??= $this->saveImage($to, (string) file_get_contents($path));
        }, $html);

        return $this->clean($html, $to);
    }

    public function imagePath(Note $n, string $name): ?string
    {
        $p = $this->dir($n).'/'.$name;

        return preg_match('#^[a-f0-9]{24}\.(jpg|png|gif|webp)$#', $name) && is_file($p) ? $p : null;
    }

    public function removeImages(Note $n): void
    {
        foreach (glob($this->dir($n).'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir($n));
    }

    public function prune(Note $n): int
    {
        $gone = 0;
        foreach (glob($this->dir($n).'/*') ?: [] as $f) {
            if (!str_contains($n->getBody(), '/images/'.basename($f)) && filemtime($f) < time() - 86400) {
                @unlink($f);
                ++$gone;
            }
        }

        return $gone;
    }
}
