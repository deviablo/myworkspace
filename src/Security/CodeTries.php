<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Member;
use Doctrine\DBAL\Connection;

/**
 * Limits guessing of codes, shared by the sign-in and the "Is it you?" check.
 * Counted before checking and in a single database step: even a hundred simultaneous attempts yield only five.
 * Then a 15-minute pause, doubled with every further round, four hours at most. A correct code resets everything.
 */
final class CodeTries
{
    private const TRIES = 5, PAUSE = 900, LONGEST = 14400;

    public function __construct(private readonly Connection $db) {}

    /**
     * Can this input be guessed? Only the app's six digits. Passkeys (JSON) and backup codes (eight characters with letters)
     * do not count and always work: otherwise someone who knows only the password could lock the person out for good.
     */
    public static function guessable(string $given): bool
    {
        return !str_starts_with(ltrim($given), '{') && !preg_match('/^(?=.*[A-Z])[A-Z0-9]{8}$/D', strtoupper((string) preg_replace('/[\s-]/', '', $given)));
    }

    public function take(Member $m): bool
    {
        $now = time();
        // Numbers are placed directly in the query: passed as text, MySQL would compare them like words. Evaluated from left to right,
        // so code_tries and code_rounds still see the old value of code_until
        $sql = \sprintf(
            'UPDATE members SET code_rounds = IF(code_until > %1$d, code_rounds, IF(code_until > %2$d AND code_tries >= %3$d, code_rounds + 1, IF(code_until > %2$d, code_rounds, 0))),
             code_tries = IF(code_until <= %1$d, 1, code_tries + 1), code_until = IF(code_until <= %1$d, %1$d + LEAST(%4$d, %5$d * POW(2, LEAST(code_rounds, 5))), code_until)
             WHERE id = ? AND (code_until <= %1$d OR code_tries < %3$d)',
            $now, $now - 86400, self::TRIES, self::LONGEST, self::PAUSE,
        );

        return 1 === (int) $this->db->executeStatement($sql, [$m->getId()]);
    }

    public function used(Member $m): bool
    {
        return 0 < (int) $this->db->fetchOne('SELECT COUNT(*) FROM members WHERE id = ? AND code_until > ? AND code_tries >= ?', [$m->getId(), time(), self::TRIES]);
    }

    /** @return bool Did someone use up all attempts in the meantime? Then they probably know the password. */
    public function reset(Member $m): bool
    {
        $tried = 0 < (int) $this->db->fetchOne('SELECT COUNT(*) FROM members WHERE id = ? AND (code_rounds > 0 OR code_tries >= ?)', [$m->getId(), self::TRIES]);
        $this->db->executeStatement('UPDATE members SET code_tries = 0, code_rounds = 0, code_until = 0 WHERE id = ?', [$m->getId()]);

        return $tried;
    }
}
