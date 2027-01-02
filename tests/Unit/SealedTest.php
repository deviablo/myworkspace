<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Install\InstallState;
use App\Service\Address;
use App\Service\Sealed;
use App\System\Files;
use App\System\Web;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Separate processes because the domain's folder is a constant. */
#[RunTestsInSeparateProcesses]
final class SealedTest extends TestCase
{
    private string $dir;
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void { $this->dir = sys_get_temp_dir().'/ws-sealed-'.bin2hex(random_bytes(4)); }
    protected function tearDown(): void { Files::remove($this->dir); }

    private function sealed(string $base, string $answer, int $status = 200): Sealed
    {
        mkdir($this->dir.'/web/public', 0755, true);
        \define('WORKSPACE_WEB', $this->dir.'/web/public');
        mkdir($this->dir.$base.'/versions/1.0.0', 0755, true);
        Files::put($this->dir.$base.'/data/address', 'https://workspace.example');
        $state = new InstallState($this->dir.$base.'/versions/1.0.0', 'prod');

        return new Sealed($state, new Address($state), new MockHttpClient(function (string $m, string $url) use ($answer, $status): MockResponse {
            $this->asked[] = $url;

            return new MockResponse($answer, ['http_code' => $status]);
        }));
    }

    public function testInsideIsCheckedOnceADayAndRepaired(): void
    {
        $s = $this->sealed('/web/system-0123456789ab', 'Forbidden', 403);
        $now = new \DateTimeImmutable('2027-01-05 10:00');
        $s->look($now);
        self::assertFalse($s->open());
        self::assertCount(\count(Sealed::FILES), $this->asked);
        self::assertSame('https://workspace.example/system-0123456789ab/data/probe.txt', $this->asked[0]);
        $base = $this->dir.'/web/system-0123456789ab';
        self::assertSame(Web::DENY, file_get_contents($base.'/.htaccess'));
        self::assertSame([true, 'web', false], [$s->choice(), $s->folder(), $s->high()]);
        unlink($base.'/data/.htaccess');
        $s->look($now->modify('+5 hours'));
        self::assertCount(\count(Sealed::FILES), $this->asked);
        $s->look($now->modify('+1 day'));
        self::assertCount(2 * \count(Sealed::FILES), $this->asked);
        self::assertSame(Web::DENY, file_get_contents($base.'/data/.htaccess'));
    }

    public function testReadableIsReported(): void
    {
        $s = $this->sealed('/web/system-0123456789ab', Sealed::MARK);
        $s->look(new \DateTimeImmutable('2027-01-05 10:00'));
        self::assertTrue($s->open());
    }

    public function testOtherPagesAreNoLeak(): void
    {
        $s = $this->sealed('/web/system-0123456789ab', '<h1>Willkommen</h1>');
        $s->look(new \DateTimeImmutable('2027-01-05 10:00'));
        self::assertFalse($s->open());
    }

    public function testOnOwnServersNothingIsAsked(): void
    {
        $s = $this->sealed('/my-workspace', Sealed::MARK);
        $s->look(new \DateTimeImmutable('2027-01-05 10:00'));
        self::assertSame([[], [], false], [$s->urls(), $this->asked, $s->open()]);
        self::assertFalse($s->choice());
    }
}
