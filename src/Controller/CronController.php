<?php

declare(strict_types=1);

namespace App\Controller;

use App\Cron\CronRunner;
use App\Install\InstallState;
use App\System\Host;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Protected cron address, called every minute by the host's cron job. */
final class CronController
{
    #[Route('/cron/{secret}', name: 'cron', requirements: ['secret' => '[a-f0-9]{32}'])]
    public function __invoke(string $secret, InstallState $state, CronRunner $runner): JsonResponse
    {
        if (!hash_equals($state->cronSecret(), $secret)) {
            throw new NotFoundHttpException();
        }
        Host::keepRunning(CronRunner::BUDGET_SECONDS + 15);

        return new JsonResponse($runner->tick());
    }
}
