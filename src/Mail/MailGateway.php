<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;

/**
 * Access to a mailbox. Real ones use IMAP (ImapGateway), the sample mailbox for development uses files (DemoGateway).
 *
 * A message in lists: array{uid: int, from: string, fromAddr: string, to: list<array{name: string, addr: string}>, cc: list<array{name: string, addr: string}>,
 *   subject: string, date: string, seen: bool, att: bool, messageId: string, inReplyTo: string, references: list<string>, preview: string, real: bool, problem?: string}; real: the sender is verified (RawMail::isReal)
 */
interface MailGateway
{
    /** Returns null if the sign-in works, otherwise the reason */
    public function test(MailAccount $a): ?Refused;

    /** @return list<array{path: string, name: string, parent: string, sep: string, special: string, unread: int, total: int}> */
    public function folders(MailAccount $a): array;

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(MailAccount $a, string $folder, int $page, int $perPage, string $filter, string $query): array;

    /**
     * If it cannot be opened, problem holds the reason (key from translations/).
     *
     * @param int  $max  do not open larger mails (bytes)
     * @param bool $data include the attachments' content (data): fetching them one by one would transfer the whole mail each time
     *
     * @return array<string, mixed>|null message with html, text, replyTo, bcc and attachments (index, name, size, mime)
     */
    public function message(MailAccount $a, string $folder, int $uid, bool $markSeen, int $max = \PHP_INT_MAX, bool $data = false): ?array;

    /** @return array{name: string, mime: string, data: string}|null */
    public function attachment(MailAccount $a, string $folder, int $uid, int $index): ?array;

    /** @param list<int> $uids */
    public function setSeen(MailAccount $a, string $folder, array $uids, bool $seen): void;

    /**
     * Returns the new UIDs in the target folder (for undo).
     *
     * @param list<int> $uids
     *
     * @return list<int>
     */
    public function move(MailAccount $a, string $folder, array $uids, string $target): array;

    /** @param list<int> $uids */
    public function delete(MailAccount $a, string $folder, array $uids): void;

    public function append(MailAccount $a, string $folder, string $raw, bool $seen): void;

    /**
     * @param list<int> $uids
     *
     * @return list<int>
     */
    public function exist(MailAccount $a, string $folder, array $uids): array;

    public function child(MailAccount $a, string $parent, string $name): string;

    public function createFolder(MailAccount $a, string $path): void;

    public function renameFolder(MailAccount $a, string $path, string $newPath): void;

    public function deleteFolder(MailAccount $a, string $path): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function findBySubject(MailAccount $a, string $folder, string $subject): array;

    /**
     * The Message-ID stays the same when folder and UID change on moving.
     *
     * @return array<string, mixed>|null
     */
    public function findById(MailAccount $a, string $folder, string $id): ?array;

    public function unreadInbox(MailAccount $a): int;

    /**
     * Without a UID, only the highest existing one.
     *
     * @return array{items: list<array<string, mixed>>, max: int}
     */
    public function inboxSince(MailAccount $a, ?int $uid): array;
}
