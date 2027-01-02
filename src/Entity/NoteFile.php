<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'note_files')]
class NoteFile
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Note::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Note $note,
        #[ORM\Column(length: 24)]
        private string $fileKey,
        #[ORM\Column(length: 200)]
        private string $name,
        #[ORM\Column(length: 100)]
        private string $mime,
        #[ORM\Column]
        private int $size,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getNote(): Note { return $this->note; }
    public function getKey(): string { return $this->fileKey; }
    public function getName(): string { return $this->name; }
    public function getMime(): string { return $this->mime; }
    public function getSize(): int { return $this->size; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** @return array{id: int|null, name: string, mime: string, size: int} */
    public function json(): array { return ['id' => $this->id, 'name' => $this->name, 'mime' => $this->mime, 'size' => $this->size]; }
}
