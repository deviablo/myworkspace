<?php

declare(strict_types=1);

namespace App\Push;

use App\Entity\PushDevice;
use App\Security\NetGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Hands notifications to the push services of Google, Apple, Microsoft and Mozilla. The browser supplies the address,
 * so it is only accepted if it belongs to one of these services. Outside production nothing ever leaves this machine:
 * it goes to a local test receiver (PUSH_RECEIVER) or nowhere.
 */
final class Courier
{
    public const OK = 'ok', GONE = 'gone', RETRY = 'retry', FAILED = 'failed';

    private const HOSTS = '/^(?:fcm\.googleapis\.com|[a-z0-9-]+\.push\.apple\.com|[a-z0-9-]+\.notify\.windows\.com|(?:[a-z0-9-]+\.)*push\.services\.mozilla\.com)$/D';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly Vapid $vapid,
        private readonly RequestStack $requests,
        #[Autowire('%kernel.environment%')] private readonly string $env,
        #[Autowire('%env(default::DEFAULT_URI)%')] private readonly ?string $uri = null,
    ) {}

    public static function allowed(string $endpoint): bool
    {
        if (\strlen($endpoint) > 1000 || !preg_match('#^https://([^/?\#@:\\\\\s]+)/[\x21-\x7e]*$#D', $endpoint, $m)) {
            return false;
        }

        return 1 === preg_match(self::HOSTS, $m[1]) && ($m[1] === parse_url($endpoint, \PHP_URL_HOST));
    }

    /**
     * All at once, so that a slow service does not hold up the others.
     *
     * @param list<array{device: PushDevice, body: string, ttl: int, urgent: bool, topic: string}> $jobs
     *
     * @return list<self::*> in the same order
     */
    public function send(array $jobs, float $seconds = 5): array
    {
        $out = $open = $ips = [];
        foreach ($jobs as $i => $j) {
            $out[$i] = self::FAILED;
            $url = $j['device']->getEndpoint();
            if (!self::allowed($url)) {
                $out[$i] = self::GONE;
                continue;
            }
            $o = ['timeout' => $seconds, 'max_duration' => $seconds, 'max_redirects' => 0];
            $head = ['TTL' => (string) $j['ttl'], 'Urgency' => $j['urgent'] ? 'high' : 'normal', 'Content-Type' => 'application/octet-stream', 'Content-Encoding' => 'aes128gcm', 'Topic' => $j['topic']];
            try {
                $o['body'] = Encryption::encrypt($j['body'], $j['device']->getP256dh(), $j['device']->getAuth());
                $head['Authorization'] = $this->vapid->header($url, $this->contact());
                if ('prod' === $this->env) {
                    $host = (string) parse_url($url, \PHP_URL_HOST);
                    $o['resolve'] = [$host => $ips[$host] ??= NetGuard::publicIp($host)];
                } elseif ('' !== $to = (string) ($_ENV['PUSH_RECEIVER'] ?? '')) {
                    $head['X-Endpoint'] = $url;
                    $url = 'http://127.0.0.1:'.(int) $to.'/';
                } else {
                    $out[$i] = self::OK;
                    continue;
                }
                $open[$i] = $this->http->request('POST', $url, $o + ['headers' => $head]);
            } catch (\InvalidArgumentException) {
                $out[$i] = self::GONE;
            } catch (\Throwable) {
                $out[$i] = self::RETRY;
            }
        }
        foreach ($open as $i => $r) {
            try {
                $s = $r->getStatusCode();
                $out[$i] = match (true) {
                    $s >= 200 && $s < 300 => self::OK,
                    404 === $s, 410 === $s => self::GONE,
                    429 === $s, $s >= 500 => self::RETRY,
                    default => self::FAILED,
                };
                $r->cancel();
            } catch (\Throwable) {
                $out[$i] = self::RETRY;
            }
        }

        return array_values($out);
    }

    private function contact(): string
    {
        $host = $this->requests->getMainRequest()?->getHttpHost() ?? (string) parse_url((string) $this->uri, \PHP_URL_HOST);

        return 'https://'.('' === $host ? 'localhost' : $host);
    }
}
