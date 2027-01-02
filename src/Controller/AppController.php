<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AppController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    #[Route('/{path}', name: 'app_spa', requirements: ['path' => '(mail|calendar|tasks|notes|settings|components)(/.*)?'], priority: -10)]
    public function index(EntityManagerInterface $em, \App\Service\Team $team, \App\Service\Updates $updates, \App\Service\Sealed $sealed, \App\Service\Address $address, Request $req): Response
    {
        /** @var Member $me */
        $me = $this->getUser();
        if ($me->isAdmin()) {
            $address->remember($req);
        }
        $ws = $em->find(WorkspaceSettings::class, 1);

        return $this->render('app.html.twig', [
            'boot' => [
                'workspace' => $ws?->getName() ?? WorkspaceSettings::NAME,
                'tried' => true === $req->getSession()->remove(\App\EventSubscriber\TwoFactorGuardSubscriber::TRIED),
                'dot' => $me->isAdmin() && ($sealed->open() || $updates->attention()),
                'single' => $team->isSingle(), 'icons' => \App\Service\AppIcon::all($ws?->getAccent() ?? \App\Service\Theme::DEFAULT),
                'me' => ['id' => $me->getId(), 'name' => $me->getName(), 'first' => $me->getFirstName(), 'login' => $me->getLogin(), 'color' => $me->getColor(), 'avatar' => $me->getAvatar(), 'role' => $me->getRole(), 'language' => $me->getLanguage()],
            ],
        ]);
    }
}
