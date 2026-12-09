<?php

namespace App\Controller;

use App\Entity\Run;
use App\Service\RunInsights;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RunController extends AbstractController
{
    /** Salle de contrôle : en direct pendant le run, en replay ensuite. */
    #[Route('/runs/{id}', name: 'run_show', methods: ['GET'])]
    public function show(Run $run, RunInsights $insights): Response
    {
        return $this->render('run/show.html.twig', ['run' => $run, 'data' => $insights->build($run)]);
    }

    /** Interrogé toutes les 1,5 s par la page (php -S est mono-processus : pas de flux poussé). */
    #[Route('/runs/{id}/live', name: 'run_live', methods: ['GET'])]
    public function live(Run $run, RunInsights $insights): JsonResponse
    {
        return $this->json($insights->build($run));
    }
}
