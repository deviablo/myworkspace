<?php

declare(strict_types=1);

namespace App\Service;

/**
 * "any" is transparent, "apple" a full square whose corners the system rounds, "maskable" the same with more margin for Android's round crop.
 * The PNGs are computed without an image library, because shared hosting does not reliably have one.
 */
final class AppIcon
{
    /** Increase when the icon changes: new addresses make devices load the new one */
    public const VERSION = 7;
    public const KINDS = ['any', 'maskable', 'apple'];
    public const SIZES = [180, 192, 512];

    /** Drawn on 96 × 96, each plate 100 × 100 in its own coordinates */
    private const X = 0.543;
    private const Y = 0.3135;
    private const SCALE = ['any' => 1.0, 'apple' => 0.74, 'maskable' => 0.62];
    private const SOCKET = [31.9, 30.4, 28.9, 27.4, 25.9];

    public static function favicon(string $accent = Theme::DEFAULT): string
    {
        return 'data:image/svg+xml,'.rawurlencode(self::svg($accent));
    }

    /** Contains the colour so that devices reload after a change */
    public static function png(string $kind, int $size, string $accent = Theme::DEFAULT): string
    {
        return '/app-symbol/'.$kind.'-'.$size.'.png?v='.self::VERSION.'&c='.ltrim(self::accent($accent), '#');
    }

    /** @return array<string, string> all three shapes for the UI */
    public static function all(string $accent): array { return ['any' => self::png('any', 192, $accent), 'maskable' => self::png('maskable', 192, $accent), 'apple' => self::png('apple', 180, $accent)]; }

    public static function svg(string $accent = Theme::DEFAULT): string
    {
        $c = self::palette($accent);
        $hex = static fn (array $x) => \sprintf('#%02x%02x%02x', ...array_map(static fn ($v) => (int) round($v), $x));
        $grad = static fn (string $id, array $g) => '<linearGradient id="'.$id.'" x2="1" y2="1"><stop stop-color="'.$hex($g[0]).'"/><stop offset="1" stop-color="'.$hex($g[1]).'"/></linearGradient>';
        $plate = static fn (float $y, string $fill, string $more = '') => '<g transform="matrix(.543 .3135 -.543 .3135 48 '.$y.')"><rect width="100" height="100" rx="20" fill="'.$fill.'"/>'.$more.'</g>';
        $edge = '<rect x="1.5" y="1.5" width="97" height="97" rx="18.5" fill="none" stroke="#fff" stroke-width="3" stroke-opacity=".6"/>';
        $fields = '';
        foreach ([23, 53] as $x) {
            foreach ([23, 53] as $y) {
                $fields .= '<rect x="'.$x.'" y="'.$y.'" width="24" height="24" rx="7.5" fill="#fff"/>';
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96"><defs>'.$grad('a', $c['base']).$grad('b', $c['mid']).$grad('c', $c['top']).'</defs>'
            .$plate(33.4, '#5d7da6').implode('', array_map(static fn (float $y) => $plate($y, '#87a6cc'), self::SOCKET))
            .$plate(24.4, 'url(#a)', '<rect x="16" y="76" width="36" height="8" rx="4" fill="#8fa9c8"/><circle cx="82" cy="80" r="8.5" fill="#1fd37e"/>')
            .$plate(11, 'url(#b)', $edge).$plate(-1.2, 'url(#c)', $edge.$fields).'</svg>';
    }

    public static function render(string $kind, int $size, string $accent = Theme::DEFAULT): string
    {
        $c = self::palette($accent);
        $scale = self::SCALE[$kind];
        $pixel = 96 / $size / $scale;
        $white = [255.0, 255.0, 255.0];
        $raw = '';
        for ($py = 0; $py < $size; ++$py) {
            $raw .= "\0";
            $ground = 'any' === $kind ? null : self::mix($white, [227.0, 234.0, 243.0], ($py + 0.5) / $size);
            for ($px = 0; $px < $size; ++$px) {
                $x = (($px + 0.5) * 96 / $size - 48) / $scale + 48;
                $y = (($py + 0.5) * 96 / $size - 48) / $scale + ('any' === $kind ? 48 : 47.7);
                $sum = [0.0, 0.0, 0.0];
                $left = 1.0;
                $put = static function (array $rgb, float $a) use (&$sum, &$left): void {
                    $a *= $left;
                    $sum = [$sum[0] + $rgb[0] * $a, $sum[1] + $rgb[1] * $a, $sum[2] + $rgb[2] * $a];
                    $left -= $a;
                };
                foreach ([[-1.2, 'top'], [11.0, 'mid']] as [$at, $name]) {
                    [$u, $v] = self::plate($x, $y, $at);
                    $in = self::cover($u, $v, 0, 0, 100, 100, 20, $pixel);
                    if ($in <= 0) {
                        continue;
                    }
                    $rgb = self::mix($c[$name][0], $c[$name][1], max(0.0, min(1.0, ($u + $v) / 200)));
                    $rgb = self::mix($rgb, $white, 0.6 * (1 - self::cover($u, $v, 3, 3, 94, 94, 17, $pixel)));
                    if ('top' === $name) {
                        $fx = $u < 50 ? 23 : 53;
                        $rgb = self::mix($rgb, $white, self::cover($u, $v, $fx, $v < 50 ? 23 : 53, 24, 24, 7.5, $pixel));
                    }
                    $put($rgb, $in);
                }
                if ($left > 0) {
                    [$u, $v] = self::plate($x, $y, 24.4);
                    $in = self::cover($u, $v, 0, 0, 100, 100, 20, $pixel);
                    if ($in > 0) {
                        $rgb = self::mix($c['base'][0], $c['base'][1], max(0.0, min(1.0, ($u + $v) / 200)));
                        $rgb = self::mix($rgb, [143.0, 169.0, 200.0], self::cover($u, $v, 16, 76, 36, 8, 4, $pixel));
                        $rgb = self::mix($rgb, [31.0, 211.0, 126.0], self::cover($u, $v, 73.5, 71.5, 17, 17, 8.5, $pixel));
                        $put($rgb, $in);
                    }
                    if ($in < 1) {
                        $side = 0.0;
                        foreach (self::SOCKET as $at) {
                            $side = max($side, self::cover(...self::plate($x, $y, $at), ...[0, 0, 100, 100, 20, $pixel]));
                        }
                        $put([135.0, 166.0, 204.0], $side);
                        $put([93.0, 125.0, 166.0], self::cover(...self::plate($x, $y, 33.4), ...[0, 0, 100, 100, 20, $pixel]));
                    }
                }
                if (null !== $ground) {
                    $put($ground, 1.0);
                }
                $alpha = 1 - $left;
                $raw .= $alpha < 0.002 ? "\0\0\0\0" : \chr((int) round($sum[0] / $alpha)).\chr((int) round($sum[1] / $alpha)).\chr((int) round($sum[2] / $alpha)).\chr((int) round($alpha * 255));
            }
        }
        return self::file($size, $raw);
    }

    public static function badge(int $size): string
    {
        $raw = '';
        $pixel = 96 / $size;
        for ($py = 0; $py < $size; ++$py) {
            $raw .= "\0";
            for ($px = 0; $px < $size; ++$px) {
                [$u, $v] = self::plate(($px + 0.5) * $pixel, ($py + 0.5) * $pixel, 16.65);
                $a = self::cover($u, $v, 0, 0, 100, 100, 20, $pixel) * (1 - self::cover($u, $v, $u < 50 ? 21 : 53, $v < 50 ? 21 : 53, 26, 26, 7.5, $pixel));
                $raw .= "\xFF\xFF\xFF".\chr((int) round($a * 255));
            }
        }

        return self::file($size, $raw);
    }

    private static function file(int $size, string $raw): string
    {
        $chunk = static fn (string $type, string $data) => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 6, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');
    }

    private static function accent(string $accent): string
    {
        $accent = strtolower($accent);

        return Theme::valid($accent) ? $accent : Theme::DEFAULT;
    }

    /**
     * @return array<string, array{array{float, float, float}, array{float, float, float}}>
     */
    private static function palette(string $accent): array
    {
        $base = [[255.0, 255.0, 255.0], [195.0, 213.0, 234.0]];
        $accent = self::accent($accent);
        if (Theme::DEFAULT === $accent) {
            return ['base' => $base, 'mid' => [[255.0, 210.0, 122.0], [227.0, 154.0, 31.0]], 'top' => [[255.0, 171.0, 120.0], [224.0, 67.0, 26.0]]];
        }
        [$h, $s, $l] = Theme::hsl($accent);
        $h *= 360;

        return ['base' => $base,
            'mid' => [self::rgb($h + 32, $s, 0.72), self::rgb($h + 32, $s * 0.9, 0.5)],
            // Very light and very dark colours stay recognisable, and the white squares stand out
            'top' => [self::rgb($h + 8, $s, max(0.55, min(0.78, $l + 0.2))), self::rgb($h, $s, max(0.3, min(0.6, $l - 0.05)))]];
    }

    /** @return array{float, float} point in a plate's coordinates */
    private static function plate(float $x, float $y, float $at): array
    {
        $a = ($x - 48) / self::X;
        $b = ($y - $at) / self::Y;

        return [($a + $b) / 2, ($b - $a) / 2];
    }

    private static function cover(float $u, float $v, float $left, float $top, float $w, float $h, float $r, float $pixel): float
    {
        $dx = $u - $left - $w / 2;
        $dy = $v - $top - $h / 2;
        $qx = abs($dx) - $w / 2 + $r;
        $qy = abs($dy) - $h / 2 + $r;
        if ($qx > 0 && $qy > 0) {
            $len = sqrt($qx * $qx + $qy * $qy);
            [$d, $gu, $gv] = [$len - $r, $qx / $len, $qy / $len];
        } elseif ($qx > $qy) {
            [$d, $gu, $gv] = [$qx - $r, 1.0, 0.0];
        } else {
            [$d, $gu, $gv] = [$qy - $r, 0.0, 1.0];
        }
        $gu = $dx < 0 ? -$gu : $gu;
        $gv = $dy < 0 ? -$gv : $gv;
        $gx = ($gu - $gv) / (2 * self::X);
        $gy = ($gu + $gv) / (2 * self::Y);

        return max(0.0, min(1.0, 0.5 - $d / sqrt($gx * $gx + $gy * $gy) / $pixel));
    }

    /**
     * @param array{float, float, float} $a
     * @param array{float, float, float} $b
     *
     * @return array{float, float, float}
     */
    private static function mix(array $a, array $b, float $t): array
    {
        return $t <= 0 ? $a : [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t];
    }

    /** @return array{float, float, float} */
    private static function rgb(float $h, float $s, float $l): array
    {
        $c = str_split(substr(Theme::fromHsl(fmod($h + 360, 360) / 360, $s, $l), 1), 2);

        return [(float) hexdec($c[0]), (float) hexdec($c[1]), (float) hexdec($c[2])];
    }
}
