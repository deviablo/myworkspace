<?php

declare(strict_types=1);

namespace App\System;

/**
 * Copies the files of a version to the public folder. What the host entered in .htaccess there
 * (such as the PHP version) stays: the workspace only maintains its own section.
 */
final class Web
{
    /**
     * Locks a folder from outside. Also for index.php, which the public folder above explicitly allows: Apache evaluates
     * FilesMatch only after the folders.
     */
    public const DENY = "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n<IfModule mod_authz_core.c>\n    <FilesMatch \"^\">\n        Require all denied\n    </FilesMatch>\n</IfModule>\n";
    private const BEGIN = '# BEGIN My Workspace', END = '# END My Workspace';

    /** @return bool false if time ran out; then simply call again */
    public static function publish(string $from, string $to, float $until): bool
    {
        // The file is called "htaccess" in the package so that it does not allow anything there yet
        $files = Files::all($from);
        // Entry point and web server rules last
        $rank = static fn (string $f): int => str_starts_with($f, '/build') ? 0 : ('/htaccess' === $f ? 2 : 1);
        usort($files, static fn ($a, $b) => [$rank($a), $a] <=> [$rank($b), $b]);
        foreach ($files as $f) {
            $new = null;
            $name = $f;
            if ('/htaccess' === $f) {
                $name = '/.htaccess';
                $new = self::rules(is_file($to.$name) ? (string) file_get_contents($to.$name) : '', (string) file_get_contents($from.$f));
                if (is_file($to.$name) && $new === file_get_contents($to.$name)) {
                    continue;
                }
            } elseif (is_file($to.$f) && filesize($to.$f) === filesize($from.$f) && hash_file('sha256', $to.$f) === hash_file('sha256', $from.$f)) {
                continue;
            }
            Files::dir(\dirname($to.$name), 0755);
            Files::put($to.$name, $new ?? (string) file_get_contents($from.$f), 0644);
            if (microtime(true) > $until) {
                return false;
            }
        }

        return true;
    }

    public static function rules(string $old, string $ours): string
    {
        $block = self::BEGIN."\n".trim($ours)."\n".self::END."\n";
        $a = strpos($old, self::BEGIN);
        $b = false === $a ? false : strpos($old, self::END, $a);
        if (false === $a || false === $b) {
            return ('' === trim($old) ? '' : rtrim($old)."\n\n").$block;
        }

        return substr($old, 0, $a).$block.ltrim(substr($old, $b + \strlen(self::END)), "\r\n");
    }
}
