<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Cron\CronRunner;
use App\Service\Changes;
use App\System\Host;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** "Anything new?" One number per area, so the browser loads only when needed. */
final class ChangesController extends ApiBase
{
    #[Route('/api/changes', methods: ['GET'])]
    public function changes(Changes $changes, CronRunner $cron): JsonResponse
    {
        $this->me();

        return new JsonResponse($changes->current() + ['help' => $cron->missing()]);
    }

    /** Without a cron job the workspace works while someone has it open. The lock inside the run ensures only one helps at a time. */
    #[Route('/api/work', methods: ['POST'])]
    public function work(Request $r, CronRunner $cron): JsonResponse
    {
        $this->me();
        $r->getSession()->save();
        Host::keepRunning(CronRunner::BUDGET_SECONDS + 15);

        return new JsonResponse(['ran' => $cron->missing() && $cron->tick(helped: true)['ran']]);
    }
}
