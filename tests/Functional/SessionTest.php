<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\EventSubscriber\SessionCookieSubscriber;
use App\Install\InstallState;
use App\Session\WorkspaceSessionHandler;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class SessionTest extends WorkspaceTestCase
{
    public function testUnknownIdsAreRefused(): void
    {
        $db = $this->em()->getConnection();
        $db->executeStatement('DELETE FROM sessions');
        $h = new WorkspaceSessionHandler(static::getContainer()->get(InstallState::class), $db);
        $id = str_repeat('a1', 16);
        $h->open('', 'ws_session');
        self::assertFalse($h->validateId($id));
        self::assertSame('', $h->read($id));
        $h->write($id, 'inhalt');
        $h->close();

        $h->open('', 'ws_session');
        self::assertTrue($h->validateId($id));
        self::assertSame('inhalt', $h->read($id));
        self::assertTrue($h->updateTimestamp($id, 'inhalt'));
        $h->write($id, 'neu');
        self::assertSame('neu', $h->read($id));
        self::assertTrue($h->destroy($id));
        $h->close();
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM sessions'));
    }

    /** A late response to a request with the old session signs nobody out */
    public function testLateAnswersLeaveTheCookieAlone(): void
    {
        $tokens = new TokenStorage();
        $s = new SessionCookieSubscriber($tokens, ['name' => 'ws_session']);
        $names = function (string $path, Cookie ...$cookies) use ($s): array {
            $r = new Response();
            array_map($r->headers->setCookie(...), $cookies);
            $s->onResponse(new ResponseEvent(static::$kernel, Request::create($path), HttpKernelInterface::MAIN_REQUEST, $r));

            return array_map(static fn (Cookie $c) => $c->getName(), $r->headers->getCookies());
        };
        $gone = new Cookie('ws_session', null, 1);
        $new = new Cookie('ws_session', 'abc');
        $other = new Cookie('ws_lang', 'de');
        self::assertSame(['ws_lang'], $names('/app-symbol/any-192.png', $gone, $other));
        self::assertSame(['ws_lang'], $names('/api/changes', $new, $other));
        self::assertSame(['ws_session'], $names('/login', $new));
        self::assertSame(['ws_session'], $names('/logout', $gone));
        // Signed in: "stay signed in" obtains a new session on a background request too
        $anna = $this->member('anna');
        $tokens->setToken(new UsernamePasswordToken($anna, 'main', $anna->getRoles()));
        self::assertSame(['ws_session'], $names('/api/changes', $new));
    }
}
