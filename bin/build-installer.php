<?php

declare(strict_types=1);

/*
 * Assembles install.php from deploy/install.php, the part for newer PHP (deploy/setup.engine.php), classes from src/System, icon and colour.
 * The download address comes from config/update.php or, for testing, from the command line.
 *   php bin/build-installer.php <target> [download address] [version; it refuses to install anything older]
 */
$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

use App\Service\AppIcon;
use App\Service\Theme;

$conf = require $root.'/config/update.php';
$classes = '';
foreach (['Host', 'Files', 'Zip', 'Package', 'Web'] as $c) {
    $src = (string) file_get_contents($root.'/src/System/'.$c.'.php');
    $classes .= preg_replace('/^<\?php\s+declare\(strict_types=1\);\s+namespace App\\\\System;\s+/', '', $src, 1, $n)."\n";
    if (1 !== $n || preg_match('/^use /m', $src)) {
        throw new RuntimeException($c.' cannot be embedded.');
    }
}
$engine = str_replace('/*CLASSES*/', $classes, (string) file_get_contents($root.'/deploy/setup.engine.php'));
$out = strtr((string) file_get_contents($root.'/deploy/install.php'), [
    "/*PROJECT*/''" => var_export($argv[2] ?? $conf['files'], true),
    "/*LEAST*/'0'" => var_export($argv[3] ?? '0', true),
    '/*CSS*/' => trim(Theme::css(Theme::DEFAULT).(string) file_get_contents($root.'/deploy/install.css')),
    '/*ICON*/' => AppIcon::svg(),
    '/*ENGINE*/' => $engine,
]);
file_put_contents($argv[1], $out);
