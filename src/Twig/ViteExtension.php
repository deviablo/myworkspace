<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ViteExtension extends AbstractExtension
{
    /** @var array<string, array{file: string, css?: list<string>, imports?: list<string>}>|null */
    private ?array $manifest = null;

    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $program) {}

    /** @return array<string, array{file: string, css?: list<string>, imports?: list<string>}> */
    private function read(): array
    {
        // Installations have each version's built UI in web/, development in public/
        foreach (['web', 'public'] as $d) {
            if (is_file($f = $this->program.'/'.$d.'/build/.vite/manifest.json')) {
                return json_decode((string) file_get_contents($f), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return [];
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('vite_tags', $this->tags(...), ['is_safe' => ['html']])];
    }

    public function tags(string $entry): string
    {
        $m = $this->manifest ??= $this->read();
        $key = 'app' === $entry ? 'assets/app/main.ts' : 'assets/'.$entry.'.ts';
        if (!isset($m[$key])) {
            return '<!-- Not built yet: npm run build -->';
        }
        // CSS of the imported chunks, then that of the entry, each only once; this way the more specific one wins
        $css = [];
        $walk = function (string $k) use (&$walk, &$css, $m): void {
            foreach ($m[$k]['imports'] ?? [] as $i) {
                $walk($i);
            }
            foreach ($m[$k]['css'] ?? [] as $c) {
                $css[$c] = true;
            }
        };
        $walk($key);
        $out = '';
        foreach (array_keys($css) as $c) {
            $out .= '<link rel="stylesheet" href="/build/'.$c.'">';
        }

        return $out.'<script type="module" src="/build/'.$m[$key]['file'].'"></script>';
    }
}
