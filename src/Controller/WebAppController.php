<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AppIcon;
use App\Service\Theme;
use App\Twig\WorkspaceExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Install as an app: manifest and icons in the workspace colour. Available without signing in, because browsers and
 * operating systems load them without a session.
 */
final class WebAppController extends AbstractController
{
    public const SHORTCUTS = ['new_event' => '/calendar?new=1', 'new_task' => '/tasks?new=1', 'new_note' => '/notes?new=1', 'new_mail' => '/mail?new=1'];

    public function __construct(
        private readonly WorkspaceExtension $ws,
        private readonly \Symfony\Contracts\Translation\TranslatorInterface $t,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.cache_dir%')] private readonly string $cacheDir,
    ) {}

    #[Route('/app-symbol/{kind}-{size}.png', requirements: ['kind' => 'any|maskable|apple', 'size' => '180|192|512'], methods: ['GET'])]
    public function icon(string $kind, int $size): Response
    {
        $accent = $this->ws->accent();
        $file = $this->cacheDir.'/app-icon/'.AppIcon::VERSION.'-'.ltrim($accent, '#').'-'.$kind.'-'.$size.'.png';
        if (!is_file($file)) {
            @mkdir(\dirname($file), 0o775, true);
            file_put_contents($file, AppIcon::render($kind, $size, $accent));
        }
        $r = new BinaryFileResponse($file, 200, ['Content-Type' => 'image/png']);
        $r->setPublic();
        $r->setMaxAge(31536000);

        return $r;
    }

    #[Route('/offline', name: 'app_offline', methods: ['GET'])]
    public function offline(): Response
    {
        $r = $this->render('offline.html.twig');
        $r->headers->set('Content-Security-Policy', "default-src 'none'; img-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");

        return $r;
    }

    /** Browsers ask for it even though every page names its icon */
    #[Route('/favicon.ico', methods: ['GET'])]
    public function favicon(): Response { return $this->icon('any', 192); }

    /** Small badge next to notifications on Android: only the shape, the system colours it */
    #[Route('/app-symbol/badge-96.png', methods: ['GET'])]
    public function badge(): Response
    {
        $r = new Response(AppIcon::badge(96), 200, ['Content-Type' => 'image/png']);
        $r->setPublic();
        $r->setMaxAge(31536000);

        return $r;
    }

    #[Route('/manifest.webmanifest', methods: ['GET'])]
    public function manifest(): Response
    {
        $name = $this->ws->name();
        // Loaded and cached without a session, hence in the workspace language
        $lang = $this->ws->language();
        $say = fn (string $k) => $this->t->trans('app.'.$k, [], null, $lang);
        $icons = [];
        foreach ([192, 512] as $size) {
            $icons[] = ['src' => $this->ws->icon('any', $size), 'sizes' => $size.'x'.$size, 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => $this->ws->icon('maskable', $size), 'sizes' => $size.'x'.$size, 'type' => 'image/png', 'purpose' => 'maskable'];
        }
        $short = static fn (string $n, string $url) => ['name' => $n, 'url' => $url, 'icons' => [['src' => $icons[0]['src'], 'sizes' => '192x192', 'type' => 'image/png']]];
        $r = new JsonResponse([
            'id' => '/', 'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'description' => $say('description'),
            'lang' => $lang, 'dir' => 'ltr', 'start_url' => '/', 'scope' => '/',
            'handle_links' => 'preferred', 'display' => 'standalone', 'display_override' => ['window-controls-overlay', 'standalone', 'minimal-ui'], 'orientation' => 'any',
            // Deliberately no theme_color: Android would also colour the bottom bar with it but knows no second colour for dark mode here
            'background_color' => Theme::vars($this->ws->accent())['light']['--accent-soft'],
            'categories' => ['productivity', 'business'],
            'launch_handler' => ['client_mode' => 'navigate-existing'],
            'icons' => $icons,
            'shortcuts' => array_map(static fn (string $k, string $url) => $short($say($k), $url), array_keys(self::SHORTCUTS), self::SHORTCUTS),
        ], 200, ['Content-Type' => 'application/manifest+json']);
        $r->setPublic();
        $r->setMaxAge(300);

        return $r;
    }
}
