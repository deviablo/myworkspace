<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Security\Crypto;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

abstract class WorkspaceTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected function tearDown(): void
    {
        \App\Tasks\Clock::set(null);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        // The program limits its own running time, which would otherwise add up over all tests
        set_time_limit(0);
        \App\Tasks\Clock::set(null);
        $this->client = static::createClient(server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        $c = static::getContainer();
        /** @var Connection $db */
        $db = $c->get(Connection::class);
        $db->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['audit_log', 'invitations', 'member_sessions', 'members', 'workspace', 'rememberme_token', 'sessions', 'events', 'event_attendees', 'workplace', 'absences', 'mail_accounts', 'shared_access', 'mail_threads', 'mail_sent_by', 'mail_outbox', 'trusted_senders', 'contacts', 'passkeys', 'event_guests', 'task_slots', 'sprints', 'revisions', 'subscriptions', 'subscription_events', 'notes', 'note_shares', 'note_pins', 'note_files', 'tasks', 'projects', 'mail_rules', 'booking_links', 'push_devices', 'push_messages'] as $t) {
            $db->executeStatement('TRUNCATE TABLE '.$t);
        }
        $db->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        /** @var InstallState $state */
        $state = $c->get(InstallState::class);
        if (!is_dir(\dirname($state->lockFile()))) {
            mkdir(\dirname($state->lockFile()), 0777, true);
        }
        file_put_contents($state->lockFile(), 'test');
        Crypto::createKey();
        // Rate limits (sign-in, second factor) would otherwise carry over between tests
        $c->get('cache.rate_limiter')->clear();
        $em = $this->em();
        $ws = new WorkspaceSettings();
        $em->persist($ws);
        $em->flush();
    }

    /** Fixed day for the tests, call before creating members; working from home and absence then exist since the 1 December before */
    protected function setToday(string $time): void
    {
        \App\Tasks\Clock::set($time);
        $since = (new \DateTimeImmutable($time))->modify('first day of december last year');
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement('UPDATE workspace SET presence_since = ?, presence_fixed = ?', [$since->format('Y-m-d'), $since->modify('-1 day')->format('Y-m-d')]);
        $this->em()->clear();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function member(string $login, string $role = Member::ROLE_USER, string $password = 'test-passwort-123', ?string $totp = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'): Member
    {
        $m = new Member(ucfirst($login).' Test', $login, Member::COLORS[0], $role);
        $m->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($m, $password));
        $m->setTotpSecret($totp);
        $em = $this->em();
        $em->persist($m);
        $em->flush();

        return $m;
    }

    /** @return array<string, mixed> */
    protected function api(string $method, string $url, ?array $body = null, bool $header = true): array
    {
        $this->client->request($method, $url, server: array_filter(['HTTP_X_WORKSPACE' => $header ? '1' : null, 'CONTENT_TYPE' => 'application/json']), content: null === $body ? null : (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @param array<string, mixed>|null $b @return array<string, mixed> */
    protected function ok(string $method, string $url, ?array $b = null): array
    {
        $r = $this->api($method, $url, $b);
        self::assertSame(200, $this->httpStatus(), $method.' '.$url.': '.json_encode($r));

        return $r;
    }

    protected function signature(int $box): string { return \App\Mail\Signature::text($this->ok('GET', "/api/mail/$box/signature")['html']); }

    protected function code(): string
    {
        // Each code is valid only once, but the tests need several within a minute
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE members SET totp_step = 0');

        return \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')->now();
    }

    protected function confirm(): void { $this->ok('POST', '/api/account/confirm', ['code' => $this->code()]); }

    /** @param array<string, mixed>|null $b */
    protected function refused(int $status, string $method, string $url, ?array $b = null, string $say = ''): void
    {
        $r = $this->api($method, $url, $b);
        self::assertSame($status, $this->httpStatus(), $method.' '.$url.': '.json_encode($r));
        self::assertStringContainsString($say, (string) ($r['error'] ?? ''));
    }

    protected function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }
}
