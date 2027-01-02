<?php

declare(strict_types=1);

namespace App\System;

use App\Install\SchemaUpdater;
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runs before the program. During an update or restore everyone sees a waiting page, and every request
 * to /_work or the cron job moves the work forward a little.
 */
final class Gate
{
    /** Maximum working time per request; many web spaces abort after 30 seconds */
    private const SECONDS = 6;

    /**
     * These requests move the work forward. The entry point (deploy/web/index.php) uses the same check, otherwise it would
     * take the new version for crashed.
     */
    private const WORK = '#^/(?:_work$|cron/)#';

    public function __construct(private readonly Paths $paths, private readonly string $program) {}

    public function pass(): void
    {
        $path = self::path();
        $work = 1 === preg_match(self::WORK, $path);
        $this->uploaded();
        if (null === Machine::job($this->paths)) {
            if ('/_work' === $path) {
                $this->json(Machine::status($this->paths));
            }

            return;
        }
        if ($work) {
            Host::keepRunning(120);
            $this->json((new Machine($this->paths, $this->url(), $this->kernel(...)))->tick(microtime(true) + self::SECONDS, \defined('WORKSPACE_DIED')));
        }
        if (Machine::paused($this->paths)) {
            $this->page(str_starts_with($path, '/api/') || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json'));
        }
    }

    private static function path(): string { return (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?'); }

    /** New files uploaded by hand: the database does not match them yet */
    private function uploaded(): void
    {
        $p = $this->paths;
        $now = Paths::versionOf($this->program);
        if (!$p->canSwitch() || '' === $now || !is_file($p->data.'/installed.lock') || is_file(Machine::file($p))) {
            return;
        }
        $was = trim((string) @file_get_contents($p->data.'/version'));
        if ($was === $now) {
            return;
        }
        if ('' === $was) {
            Files::put($p->data.'/version', $now."\n");

            return;
        }
        if (trim((string) @file_get_contents($p->data.'/refused')) === self::mark($p, $now)) {
            // Failed last time. If the old version is still there, it keeps running, otherwise only a new upload helps
            if (is_file($p->version($was).'/public/index.php')) {
                Files::put($p->base.'/current', $was."\n", 0644);
                // Exactly one leading slash, otherwise "//other.example" would lead to another server
                header('Location: /'.ltrim((string) ($_SERVER['REQUEST_URI'] ?? ''), '/\\'), true, 307);
                exit;
            }
            http_response_code(503);
            $this->html('refused', false);
        }
        try {
            Machine::start($p, 'files', ['home' => is_file($p->version($was).'/public/index.php') ? $was : $now, 'target' => $now]);
        } catch (\RuntimeException) {
            // Another request was faster
        }
        clearstatcache();
    }

    /** Uploading the same files again counts as a new attempt */
    public static function mark(Paths $p, string $version): string { return $version.' '.(int) @filemtime($p->version($version).'/FILES'); }

    private function url(): string
    {
        if (!isset($_ENV['DATABASE_URL'])) {
            (new Dotenv())->bootEnv($this->program.'/.env');
        }

        // "%" is doubled in the settings so that Symfony does not take it for a placeholder
        return str_replace('%%', '%', (string) ($_ENV['DATABASE_URL'] ?? ''));
    }

    private function kernel(string $step): void
    {
        $env = (string) ($_ENV['APP_ENV'] ?? 'prod');
        $k = new Kernel($env, 'dev' === $env);
        $k->boot();
        if ('warm' === $step) {
            return;
        }
        $schema = $k->getContainer()->get(SchemaUpdater::class);
        if (!$schema instanceof SchemaUpdater) {
            throw new \LogicException();
        }
        if ('migrate' === $step) {
            $schema->run();

            return;
        }
        if ($schema->pending() > 0) {
            throw new \RuntimeException('system.crashed');
        }
        $r = $k->handle(Request::create('https://localhost/login'));
        if (200 !== $r->getStatusCode() || !str_contains((string) $r->getContent(), 'name="password"')) {
            throw new \RuntimeException('system.crashed');
        }
    }

    /** @param array<string, mixed> $d */
    private function json(array $d): never
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        exit(json_encode($d));
    }

    private function page(bool $api): never
    {
        http_response_code(503);
        header('Retry-After: 5');
        header('X-Workspace-Pause: 1');
        if ($api) {
            $this->json(['paused' => true]);
        }
        $this->html('wait', true);
    }

    private function html(string $key, bool $poll): never
    {
        $lang = str_starts_with(strtolower((string) ($_COOKIE['ws_lang'] ?? $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'de')), 'de') ? 'de' : 'en';
        $t = (require $this->program.'/translations/system.php')[$lang];
        $look = Machine::job($this->paths)['look'] ?? Files::json($this->paths->data.'/look.json') ?? [];
        $e = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'");
        $icon = \is_string($look['icon'] ?? null) && str_starts_with($look['icon'], 'data:image/svg+xml,') ? $look['icon'] : '';
        $css = \is_string($look['css'] ?? null) ? str_replace('<', '', $look['css']) : \App\Service\Theme::css(\App\Service\Theme::DEFAULT);
        echo '<!DOCTYPE html><html lang="'.$lang.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>'.$e($t[$key]).'</title><style>'.$css.<<<'CSS'
            :root{color-scheme:light dark;--bg:#f4f3f1;--paper:#fff;--ink:#1f1e1c;--muted:#6d6962;--line:#ebe8e3}
            @media(prefers-color-scheme:dark){:root{--bg:#121211;--paper:#1c1c1a;--ink:#f1efeb;--muted:#a29e96;--line:#2e2d2a}}
            *{box-sizing:border-box}html,body{margin:0;height:100%}
            body{display:flex;align-items:center;justify-content:center;padding:20px;color:var(--ink);font:15px/1.5 "Ubuntu Sans",Ubuntu,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:radial-gradient(circle at 88% -6%,color-mix(in srgb,var(--accent) 18%,transparent) 0 220px,transparent 221px),radial-gradient(circle at 6% 108%,color-mix(in srgb,var(--accent) 11%,transparent) 0 260px,transparent 261px),var(--bg)}
            main{width:100%;max-width:420px;padding:40px 32px 36px;border:1px solid var(--line);border-radius:24px;background:var(--paper);text-align:center;box-shadow:0 24px 60px rgba(31,30,28,.12)}
            img{display:block;width:112px;height:112px;margin:0 auto 18px}h1{margin:0;font-size:24px;letter-spacing:-.01em}p{margin:6px 0 0;color:var(--muted)}
            i{display:block;height:6px;margin:24px auto 0;width:180px;border-radius:3px;background:var(--line);overflow:hidden}i::after{content:"";display:block;height:100%;width:40%;border-radius:3px;background:var(--accent);animation:g 1.4s ease-in-out infinite alternate}@keyframes g{to{transform:translateX(150%)}}@media(prefers-reduced-motion:reduce){i::after{animation:none;width:100%}}
            CSS;
        echo '</style></head><body><main>'.('' === $icon ? '' : '<img src="'.$e($icon).'" alt="">').'<h1>'.$e($t[$key]).'</h1><p>'.$e($t['wait' === $key && Machine::status($this->paths)['old'] ? 'wait_old_text' : $key.'_text']).'</p>'.($poll ? '<i role="progressbar" aria-label="'.$e($t[$key]).'"></i>' : '').'</main>';
        if ($poll) {
            echo '<script>(async function go(){try{const r=await fetch("/_work",{cache:"no-store"});if(r.ok&&!(await r.json()).active){location.reload();return}}catch{}setTimeout(go,1000)})()</script>';
        }
        exit('</body></html>');
    }
}
