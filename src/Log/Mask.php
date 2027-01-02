<?php

declare(strict_types=1);

namespace App\Log;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/** Secret links do not belong in any log */
#[AsMonologProcessor]
final class Mask
{
    private const SECRET = ['token', 'secret', 'setup', 'password', 'code'];

    public function __invoke(LogRecord $r): LogRecord
    {
        return $r->with(message: self::text($r->message), context: self::all($r->context));
    }

    public static function text(string $s): string
    {
        return (string) preg_replace(['~/(cron|invite|reply|book)/[A-Za-z0-9_-]{8,}~', '~([?&]setup=)[A-Za-z0-9]+~'], ['/$1/…', '$1…'], $s);
    }

    /** @return array<string, mixed> the way Monolog writes an error, but without secret parts */
    private static function error(\Throwable $e, int $deep = 0): array
    {
        $trace = array_map(static fn (array $t): string => ($t['file'] ?? '').':'.($t['line'] ?? ''), \array_slice($e->getTrace(), 0, 15));

        return ['class' => $e::class, 'message' => self::text($e->getMessage()), 'code' => $e->getCode(), 'file' => $e->getFile().':'.$e->getLine(), 'trace' => $trace]
            + (null !== $e->getPrevious() && $deep < 5 ? ['previous' => self::error($e->getPrevious(), $deep + 1)] : []);
    }

    /**
     * @param array<mixed> $x
     *
     * @return array<mixed>
     */
    private static function all(array $x): array
    {
        foreach ($x as $k => $v) {
            $x[$k] = match (true) {
                \is_string($k) && \in_array($k, self::SECRET, true) && \is_scalar($v) => '…',
                \is_string($v) => self::text($v),
                \is_array($v) => self::all($v),
                $v instanceof \Throwable => self::error($v),
                default => $v,
            };
        }

        return $x;
    }
}
