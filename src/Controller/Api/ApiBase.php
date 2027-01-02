<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use App\Service\Confirm;
use App\Service\Team;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

abstract class ApiBase extends AbstractController
{
    protected const VIEWABLE = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'text/plain'];

    public static function getSubscribedServices(): array
    {
        return parent::getSubscribedServices() + [Team::class => Team::class, Confirm::class => Confirm::class, 'translator' => TranslatorInterface::class];
    }

    protected function me(): Member
    {
        $u = $this->getUser();
        if (!$u instanceof Member) {
            throw $this->createAccessDeniedException();
        }

        return $u;
    }

    protected function isSingle(): bool
    {
        /** @var Team $team */
        $team = $this->container->get(Team::class);

        return $team->isSingle();
    }

    protected function teamOnly(): ?JsonResponse
    {
        return $this->isSingle() ? $this->fail('api.team_only', 409) : null;
    }

    /** Requires a fresh confirmation. The UI then asks on its own and sends the same request again (api.ts). */
    protected function unsure(Request $r): ?JsonResponse
    {
        /** @var Confirm $confirm */
        $confirm = $this->container->get(Confirm::class);

        return $confirm->valid($this->me(), $r) ? null : new JsonResponse(['error' => $this->say('system.confirm'), 'confirm' => true], 403);
    }

    /** Files above the web space's limit never reach us: the number of MB that actually work */
    protected static function uploadLimit(int $max): string
    {
        $limits = array_filter([$max, ini_parse_quantity((string) \ini_get('upload_max_filesize')), ini_parse_quantity((string) \ini_get('post_max_size'))], static fn (int $x) => $x > 0);

        return (string) max(1, min($limits) >> 20);
    }

    protected static function fileHeaders(Response $resp, string $name, string $mime, bool $inline): void
    {
        $name = str_replace(['/', '\\'], '_', $name);
        $ascii = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) (iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name)), '_') ?: 'file';
        $resp->headers->set('X-Content-Type-Options', 'nosniff');
        $resp->headers->set('Content-Disposition', HeaderUtils::makeDisposition($inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $name, $ascii));
        // PDF needs the browser's built-in viewer; everything else is sandboxed
        $resp->headers->set('Content-Security-Policy', 'application/pdf' === $mime ? "default-src 'none'; object-src 'self'; img-src 'self' data:; style-src 'unsafe-inline'" : "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
    }

    protected static function str(mixed $v): string { return \is_scalar($v) ? (string) $v : ''; }

    /** @param array<string, string> $with */
    protected function say(string $key, array $with = []): string
    {
        /** @var TranslatorInterface $t */
        $t = $this->container->get('translator');

        return $t->trans($key, $with);
    }

    /** @return array<string, mixed> */
    protected function body(Request $r): array
    {
        $d = json_decode($r->getContent() ?: '{}', true);

        return \is_array($d) ? $d : [];
    }

    /**
     * $message is a key from translations/; any other text is shown as it is
     *
     * @param array<string, string> $with
     */
    protected function fail(string $message, int $status = 422, array $with = []): JsonResponse
    {
        return new JsonResponse(['error' => $this->say($message, $with)], $status);
    }

    /** @return array<string, mixed> */
    protected function memberJson(Member $m): array
    {
        return [
            'id' => $m->getId(), 'name' => $m->getName(), 'first' => $m->getFirstName(), 'login' => $m->getLogin(),
            'color' => $m->getColor(), 'avatar' => $m->getAvatar(), 'role' => $m->getRole(),
            'lastActive' => $m->getLastActiveAt()?->format(DATE_ATOM),
        ];
    }
}
