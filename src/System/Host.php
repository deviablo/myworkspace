<?php

declare(strict_types=1);

namespace App\System;

/** Functions some web spaces disable: calling one throws an error in PHP that "@" does not suppress. */
final class Host
{
    public static function keepRunning(int $seconds): void
    {
        \function_exists('ignore_user_abort') && ignore_user_abort(true);
        \function_exists('set_time_limit') && @set_time_limit($seconds);
    }

    /** @return int|null null = cannot be determined */
    public static function free(string $dir): ?int
    {
        $n = \function_exists('disk_free_space') ? @disk_free_space($dir) : false;

        return false === $n ? null : (int) $n;
    }

    public static function total(string $dir): ?int
    {
        $n = \function_exists('disk_total_space') ? @disk_total_space($dir) : false;

        return false === $n ? null : (int) $n;
    }
}
