<?php

declare(strict_types=1);

namespace App\System;

/**
 * Where things are. In an installation the program versions lie side by side and the data is separate:
 *
 *   <base>/versions/1.0.0/   program, never modified
 *   <base>/data/             settings, keys, backups, images; no update touches them
 *   <base>/current           number of the running version
 *
 * In development both are in the project folder, with the data in var/.
 */
final class Paths
{
    private function __construct(public readonly string $program, public readonly string $data, public readonly ?string $base) {}

    public static function of(string $program, string $env = 'prod'): self
    {
        if ('versions' === basename(\dirname($program))) {
            $base = \dirname($program, 2);

            return new self($program, $base.'/data', $base);
        }

        // Each parallel test process has its own files, separate from the development installation
        return new self($program, $program.'/var'.('test' === $env ? '/test'.preg_replace('/\W/', '', (string) ($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN'))) : ''), null);
    }

    public function canSwitch(): bool { return null !== $this->base; }
    public function envFile(): string { return $this->data === $this->program.'/var' ? $this->program.'/.env.local' : $this->data.'/.env.local'; }
    public function keys(): string { return $this->data.'/keys'; }
    public function backups(): string { return $this->data.'/backups'; }
    public function work(): string { return $this->data.'/work'; }
    public function version(string $v): string { return ($this->base ?? '').'/versions/'.$v; }
    public function web(): string { return \defined('WORKSPACE_WEB') ? (string) \constant('WORKSPACE_WEB') : (null === $this->base ? $this->program.'/public' : $this->base.'/public'); }

    /**
     * The folder holding "public" and, next to it, program and data, as install.php sets it up.
     * null on own servers, where the domain always points to "public".
     */
    public function outer(): ?string
    {
        $web = realpath($this->web());
        $base = null === $this->base ? false : realpath($this->base);

        return false !== $web && false !== $base && 'public' === basename($web) && \dirname($web) === \dirname($base) && str_starts_with(basename($base), 'system-') ? \dirname($web) : null;
    }

    /** @return list<string> this program and all versions next to it; together they know all tables */
    public function programs(): array { return array_values(array_unique([$this->program, ...(null === $this->base ? [] : (glob($this->base.'/versions/*', \GLOB_ONLYDIR) ?: []))])); }

    /** "1.0.0-13" becomes "1.0.0 (13)"; the second number is the build, see bin/build-release.sh */
    public static function label(string $version): string { return (string) preg_replace('/^(\d+(?:\.\d+)+)-(\d+)$/D', '$1 ($2)', $version); }

    /** Empty in development */
    public static function versionOf(string $program): string
    {
        return is_file($program.'/VERSION') ? (string) preg_replace('/[^a-z0-9.-]/i', '', (string) file_get_contents($program.'/VERSION')) : '';
    }

    /** The lock applies to the whole database server, so the name must be unique to this workspace */
    public function cronLock(): string { return 'ws_'.substr(hash('sha256', $this->data.@file_get_contents($this->keys().'/cron.secret')), 0, 40); }

    public function current(): string
    {
        $v = null === $this->base ? '' : trim((string) @file_get_contents($this->base.'/current'));

        return preg_match('/^[a-z0-9][a-z0-9.-]{0,60}$/iD', $v) ? $v : '';
    }
}
