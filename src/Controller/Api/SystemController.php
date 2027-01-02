<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\WorkspaceSettings;
use App\Service\AppIcon;
use App\Service\Audit;
use App\Service\Backup;
use App\Service\Confirm;
use App\Service\Theme;
use App\Service\Updates;
use App\System\Files;
use App\System\Paths;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/** Anything that triggers something needs a fresh confirmation. */
#[Route('/api/admin/system')]
final class SystemController extends ApiBase
{
    private const SECONDS = 6;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Backup $backup,
        private readonly Updates $updates,
        private readonly Confirm $confirm,
        private readonly Audit $audit,
        private readonly \App\Install\InstallState $state,
    ) {}

    #[Route('', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $f = $this->state->paths->data.'/result.json';
        $res = Files::json($f);

        return new JsonResponse([
            'version' => Paths::label($this->updates->version()), 'dot' => $this->updates->attention(),
            'update' => ['possible' => $this->updates->possible(), 'project' => $this->updates->project(), 'hintOn' => $this->ws()->wantsUpdateHint(), 'hint' => self::named($this->updates->hint()), 'previous' => self::named($this->updates->previous())],
            'backups' => $this->backup->store->list(), 'days' => $this->updates->daysSinceDownload(), 'downloaded' => $this->ws()->getBackupDownloadedAt()?->format(\DATE_ATOM),
            'result' => null !== $res && $res['at'] > time() - 3600 ? ['ok' => $res['ok'], 'kind' => $res['kind'], 'version' => Paths::label((string) $res['version']), 'at' => $res['at'], 'error' => null === $res['error'] ? null : $this->say($res['error'])] : null,
        ]);
    }

    /**
     * @param array<string, mixed>|null $x
     *
     * @return array<string, mixed>|null
     */
    private static function named(?array $x): ?array { return null === $x ? null : ['version' => Paths::label((string) $x['version'])] + $x; }

    #[Route('/hint', methods: ['PUT'])]
    public function hint(Request $r): JsonResponse
    {
        $this->ws()->setUpdateHint(true === ($this->body($r)['on'] ?? null));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }


    #[Route('/upload/{id}', methods: ['PUT'], requirements: ['id' => '[a-f0-9]{32}'])]
    public function upload(string $id, Request $r): JsonResponse
    {
        // Every upload starts at 0: whoever finds a signed-in computer cannot fill the web space or remove another upload
        if (0 === $r->query->getInt('at') && null !== $no = $this->unsure($r)) {
            return $no;
        }
        $r->getSession()->save();

        return $this->try(fn (): array => ['at' => $this->backup->receive($id, $r->query->getInt('at'), $r->getContent())]);
    }


    #[Route('/export', methods: ['POST'])]
    public function export(Request $r): JsonResponse
    {
        return $this->sure($r, function () use ($r): array {
            $id = $this->backup->export(self::str($this->body($r)['password'] ?? ''));
            $this->audit->log($this->me(), 'backup_export');

            return ['id' => $id, 'done' => false];
        });
    }

    #[Route('/export/step', methods: ['POST'])]
    public function exportStep(Request $r): JsonResponse
    {
        $r->getSession()->save();

        return $this->try(fn (): array => $this->backup->exportStep(microtime(true) + self::SECONDS));
    }

    #[Route('/export/{id}', methods: ['GET'], requirements: ['id' => '[a-f0-9]{32}'])]
    public function download(string $id, Request $r): Response
    {
        $file = $this->confirm->valid($this->me(), $r) ? $this->backup->exported($id) : null;
        if (null === $file) {
            throw $this->createNotFoundException();
        }
        $this->ws()->setBackupDownloadedAt(new \DateTimeImmutable());
        $this->em->flush();
        $r->getSession()->save();
        $res = new BinaryFileResponse($file, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store'], false);
        $res->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'my-workspace-'.date('Y-m-d').'.backup');

        return $res;
    }


    #[Route('/restore', methods: ['POST'])]
    public function choose(Request $r): JsonResponse
    {
        $b = $this->body($r);

        return $this->sure($r, function () use ($b): array {
            $pick = $this->backup->choose(\is_string($b['id'] ?? null) ? $b['id'] : null, \is_string($b['upload'] ?? null) ? $b['upload'] : null, self::str($b['password'] ?? ''));

            return ['pick' => $pick] + $this->backup->chooseStep(microtime(true) + 1);
        });
    }

    #[Route('/restore/step', methods: ['POST'])]
    public function chooseStep(Request $r): JsonResponse
    {
        $r->getSession()->save();

        return $this->try(fn (): array => $this->backup->chooseStep(microtime(true) + self::SECONDS));
    }

    #[Route('/restore/start', methods: ['POST'])]
    public function restore(Request $r): JsonResponse
    {
        return $this->sure($r, function () use ($r): array {
            $this->audit->log($this->me(), 'backup_restore');
            $this->backup->restore(self::str($this->body($r)['pick'] ?? ''), $this->me()->getId(), $this->look());

            return ['started' => true];
        });
    }


    #[Route('/update/inspect', methods: ['POST'])]
    public function inspect(Request $r): JsonResponse
    {
        return $this->try(fn (): array => (array) self::named($this->updates->inspect(self::str($this->body($r)['upload'] ?? ''))));
    }

    #[Route('/update/fetch', methods: ['POST'])]
    public function fetch(Request $r): JsonResponse
    {
        if (null !== $no = $this->unsure($r)) {
            return $no;
        }
        $r->getSession()->save();

        return $this->try(fn (): array => $this->updates->fetch(self::str($this->body($r)['upload'] ?? '')));
    }

    #[Route('/update/install', methods: ['POST'])]
    public function install(Request $r): JsonResponse
    {
        return $this->sure($r, function () use ($r): array {
            $res = $this->updates->install(self::str($this->body($r)['upload'] ?? ''), $this->me()->getId(), $this->look());
            if ($res['started']) {
                $this->audit->log($this->me(), 'update_started');
            }

            return $res;
        });
    }

    #[Route('/update/back', methods: ['POST'])]
    public function back(Request $r): JsonResponse
    {
        return $this->sure($r, function (): array {
            $this->audit->log($this->me(), 'update_back');
            $this->updates->back($this->me()->getId(), $this->look());

            return ['started' => true];
        });
    }


    /** @param \Closure(): array<string, mixed> $do */
    private function sure(Request $r, \Closure $do): JsonResponse
    {
        return $this->unsure($r) ?? $this->try($do);
    }

    /** @param \Closure(): array<string, mixed> $do */
    private function try(\Closure $do): JsonResponse
    {
        try {
            return new JsonResponse($do());
        } catch (\RuntimeException $e) {
            if (preg_match('/^(?:backup|update|system)\.[a-z_]+$/D', $e->getMessage())) {
                return $this->fail($e->getMessage());
            }
            throw $e;
        }
    }

    /** @return array{css: string, icon: string} for the page shown while the workspace is paused */
    private function look(): array { return ['css' => Theme::css($this->ws()->getAccent()), 'icon' => AppIcon::favicon($this->ws()->getAccent())]; }

    private function ws(): WorkspaceSettings { return $this->em->find(WorkspaceSettings::class, 1) ?? throw $this->createNotFoundException(); }
}
