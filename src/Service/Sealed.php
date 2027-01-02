<?php

declare(strict_types=1);

namespace App\Service;

use App\Install\InstallState;
use App\System\Files;
use App\System\Web;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * If the domain points to "public", the web server cannot reach program and data at all. If it points to the folder itself, only rules block
 * access, and a move at the host or a deleted .htaccess can lift them later. Hence the daily check.
 */
final class Sealed
{
    public const MARK = 'My Workspace probe: this file must not be readable from the internet.';
    /** Some servers deliver certain extensions without applying the rules */
    public const FILES = ['data/probe.txt', 'data/probe.json', 'data/probe.log', 'data/probe.jpg', 'data/probe.key', 'data/probe.wsb'];

    public function __construct(private readonly InstallState $state, private readonly Address $address, private readonly HttpClientInterface $http) {}

    public function choice(): bool { return null !== $this->state->paths->outer(); }
    public function folder(): string { return basename($this->state->paths->outer() ?? ''); }
    public function high(): bool { return \defined('WORKSPACE_LEVEL') && 'high' === \constant('WORKSPACE_LEVEL'); }

    /** @return list<string> addresses of the probe files; empty on own servers */
    public function urls(): array
    {
        return $this->choice() ? array_map(fn (string $f) => '/'.basename((string) $this->state->paths->base).'/'.$f, self::FILES) : [];
    }

    public function repair(): void
    {
        if ([] === $this->urls()) {
            return;
        }
        $base = (string) $this->state->paths->base;
        foreach (['', '/data', '/versions'] as $d) {
            if (Web::DENY !== @file_get_contents($base.$d.'/.htaccess')) {
                Files::put($base.$d.'/.htaccess', Web::DENY, 0644);
            }
        }
        foreach (self::FILES as $f) {
            if (self::MARK !== @file_get_contents($base.'/'.$f)) {
                Files::put($base.'/'.$f, self::MARK, 0644);
            }
        }
    }

    /** If the server may not fetch itself, the admin's browser does it (SystemView). */
    public function look(\DateTimeImmutable $now): void
    {
        $f = $this->state->paths->data.'/sealed.json';
        $url = $this->address->known();
        $urls = $this->urls();
        if ([] === $urls || null === $url || (Files::json($f)['at'] ?? 0) > $now->getTimestamp() - 86400) {
            return;
        }
        $this->repair();
        $open = false;
        foreach ($urls as $u) {
            try {
                $r = $this->http->request('GET', $url.$u, ['timeout' => 3, 'max_duration' => 4, 'max_redirects' => 0]);
                $open = 200 === $r->getStatusCode() && str_contains($r->getContent(false), self::MARK);
            } catch (\Throwable) {
                break;
            }
            if ($open) {
                break;
            }
        }
        Files::putJson($f, ['at' => $now->getTimestamp(), 'open' => $open]);
    }

    public function open(): bool { return [] !== $this->urls() && true === (Files::json($this->state->paths->data.'/sealed.json')['open'] ?? false); }
}
