<?php

declare(strict_types=1);

use App\Kernel;
use App\System\Gate;
use App\System\Paths;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\ErrorHandler\Debug;

/*
 * Runs before every start of the program: loads the settings and checks whether an update or restore is in progress.
 * In an installation the settings are stored with the data, not with the program. Returns the kernel.
 */
return (static function (string $program): Kernel {
    require_once $program.'/vendor/autoload.php';
    if ('versions' === basename(dirname($program))) {
        ini_set('display_errors', '0');
        $env = new Dotenv();
        $env->load($program.'/.env');
        if (is_file($f = dirname($program, 2).'/data/.env.local')) {
            $env->load($f);
        }
        $_SERVER += $_ENV;
    } else {
        (new Dotenv())->bootEnv($program.'/.env');
    }
    if (\PHP_SAPI !== 'cli') {
        (new Gate(Paths::of($program), $program))->pass();
    }
    $debug = filter_var($_SERVER['APP_DEBUG'] ?? 'prod' !== $_SERVER['APP_ENV'], \FILTER_VALIDATE_BOOL);
    if ($debug) {
        umask(0000);
        Debug::enable();
    }

    return new Kernel((string) $_SERVER['APP_ENV'], $debug);
})(dirname(__DIR__));
