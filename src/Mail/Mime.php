<?php

declare(strict_types=1);

namespace App\Mail;

use Webklex\PHPIMAP\EncodingAliases;

final class Mime
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, "m\u{E4}r" => 3, 'mrz' => 3, 'apr' => 4, 'may' => 5, 'mai' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'okt' => 10, 'nov' => 11, 'dec' => 12, 'dez' => 12];

    /** Old programs write umlauts without naming a charset, almost always in Windows-1252 */
    public static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_scrub(mb_convert_encoding($s, 'UTF-8', 'Windows-1252'), 'UTF-8');
    }

    /** For one line in the interface: no control characters, including those that reverse the text direction ("gpj.exe") */
    public static function clean(string $s): string
    {
        return trim((string) preg_replace(['/[\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '/[\x00-\x1F\x7F]+/'], ['', ' '], self::utf8($s)));
    }

    /**
     * @return list<string>
     */
    public static function ids(string $s): array
    {
        return array_values(array_filter(array_map(static fn (string $x) => trim($x, '<> '), preg_split('/[\s,]+/', trim($s)) ?: [])));
    }

    /** Shown as an image in the text, so no attachment. Everything else must be visible, however the program labels it. */
    public static function embedded(string $cid, string $html): bool
    {
        return '' !== $cid && (str_contains($html, 'cid:'.$cid) || str_contains($html, 'cid:'.rawurlencode($cid)));
    }

    /** Consecutive encoded words belong together: some programs split in the middle of an umlaut. */
    public static function decode(string $s): string
    {
        $s = self::utf8($s);
        if (!str_contains($s, '=?')) {
            return $s;
        }

        return (string) preg_replace_callback('/=\?[^?\s]{1,40}+\?[bq]\?[^?]*+\?=(?:\s*+=\?[^?\s]{1,40}+\?[bq]\?[^?]*+\?=)*+/i', static function (array $run): string {
            preg_match_all('/=\?([^?\s]{1,40}+)\?([bq])\?([^?]*+)\?=/i', $run[0], $words, PREG_SET_ORDER);
            $out = $bytes = $last = '';
            foreach ($words as [, $set, $kind, $text]) {
                $set = strtolower((string) strtok($set, '*'));
                if ($set !== $last) {
                    $out .= self::charset($bytes, $last);
                    $bytes = '';
                    $last = $set;
                }
                $bytes .= 'b' === strtolower($kind) ? (string) base64_decode($text) : quoted_printable_decode(str_replace('_', '=20', $text));
            }

            return $out.self::charset($bytes, $last);
        }, $s);
    }

    private static function charset(string $bytes, string $set): string
    {
        // "iso-8859-1" almost always means Windows-1252 (€, –, “”), which utf8() assumes for anything that is not UTF-8
        if ('' === $bytes || \in_array($set, ['utf-8', 'us-ascii', 'ascii'], true)) {
            return self::utf8($bytes);
        }
        if (\in_array($set, ['iso-8859-1', 'iso8859-1', 'latin1', 'l1'], true)) {
            return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        try {
            $s = @iconv(EncodingAliases::get($set, 'windows-1252'), 'UTF-8//IGNORE', $bytes);
        } catch (\Throwable) {
            $s = false;
        }

        return self::utf8(false === $s || '' === $s ? $bytes : $s);
    }

    /**
     * Addresses of a header, read in a single pass: regular expressions take minutes on thousands of commas.
     *
     * @return list<array{name: string, addr: string}>
     */
    public static function addresses(string $s): array
    {
        $out = [];
        $cur = '';
        $quoted = false;
        for ($i = 0, $n = \strlen($s); $i <= $n && \count($out) < 500; ++$i) {
            $c = $s[$i] ?? ',';
            if ($i < $n && $quoted && '\\' === $c) {
                $cur .= $c.($s[++$i] ?? '');
            } elseif ($i === $n || (!$quoted && (',' === $c || ';' === $c))) {
                $a = self::address(trim($cur));
                if (null !== $a) {
                    $out[] = $a;
                }
                $cur = '';
            } else {
                $quoted = '"' === $c ? !$quoted : $quoted;
                $cur .= $c;
            }
        }

        return $out;
    }

    /** @return array{name: string, addr: string}|null */
    private static function address(string $s): ?array
    {
        $open = strrpos($s, '<');
        if (false !== $open) {
            $name = trim(substr($s, 0, $open));
            $addr = strtok(substr($s, $open + 1).'>', '>');
        } else {
            $name = '';
            $addr = array_find(preg_split('/[\s()]+/', $s) ?: [], static fn (string $x) => str_contains($x, '@')) ?? '';
        }
        $addr = mb_strtolower((string) preg_replace('/[\s<>"\']+/u', '', self::clean((string) $addr)));
        if ('' === $addr) {
            return null;
        }
        if (\strlen($name) > 1 && '"' === $name[0] && str_ends_with($name, '"')) {
            $name = stripslashes(substr($name, 1, -1));
        }
        $name = mb_substr(trim(self::clean(self::decode($name)), " '"), 0, 200);
        // "Boss <boss@company.com>" as the name of a completely different address: then only the real one counts
        preg_match_all('/[^\s<>()\[\]"\',;@]{1,64}+@[^\s<>()\[\]"\',;]+/u', str_replace(['＠', '﹫'], '@', $name), $m);
        if (array_diff(array_map(mb_strtolower(...), $m[0]), [$addr])) {
            $name = '';
        }

        return ['name' => $name, 'addr' => mb_substr($addr, 0, 320)];
    }

    public static function date(string $s): ?\DateTimeImmutable
    {
        if (!preg_match('/(\d{1,2})[\s.-]+(\p{L}{3})\p{L}*\.?[\s-]+(\d{4}|\d{2})[\s,]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([+-]\d{4}|[A-Z]{1,4}\b)?/iu', self::utf8(substr($s, 0, 200)), $m)) {
            return null;
        }
        $month = self::MONTHS[mb_strtolower($m[2])] ?? 0;
        $year = (int) $m[3] + (\strlen($m[3]) > 2 ? 0 : ((int) $m[3] < 70 ? 2000 : 1900));
        if (!checkdate($month, (int) $m[1], $year) || $year < 1970 || $year > 2100 || $m[4] > 23 || $m[5] > 59) {
            return null;
        }
        try {
            $zone = new \DateTimeZone($m[7] ?? 'UTC');
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('now', $zone))->setDate($year, $month, (int) $m[1])->setTime((int) $m[4], (int) $m[5], min(59, (int) ($m[6] ?? 0)));
    }
}
