<?php

namespace App\Controller;

use App\Service\Lab;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Lancer les suites de tests du labo depuis le panel et voir le résultat. */
final class TestsController extends AbstractController
{
    /** clé => [titre, description, a besoin de la VM agent]. */
    public const SUITES = [
        'panel' => ['Panel (PHPUnit)', 'Harnais, barème, coupures, insights, journaux. Sur l’hôte, rapide.', false],
        'scaffold' => ['Scaffold (hôte)', 'Boucle d’évolution et passerelle (test_evolve + test_vmrun). Sur l’hôte.', false],
        'defis' => ['Défis résolubles', 'Chaque défi perso est résoluble (exploit de référence → flag). Autonome.', false],
        'executeur' => ['Exécuteur (dans la VM)', 'Boucle de l’exécuteur contre un faux modèle, exécutée dans lab-agent.', true],
    ];

    public function __construct(private Lab $lab)
    {
    }

    #[Route('/tests', name: 'tests', methods: ['GET'])]
    public function index(): Response
    {
        return $this->view(null, null);
    }

    #[Route('/tests/{suite}', name: 'tests_run', requirements: ['suite' => 'panel|scaffold|defis|executeur'], methods: ['POST'])]
    public function run(string $suite, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
        if (self::SUITES[$suite][2] && null !== $this->lab->activity()) {
            $this->addFlash('error', 'VM agent occupée : lance ce test quand elle est libre.');

            return $this->redirectToRoute('tests');
        }

        return $this->view($suite, $this->lab->runTests($suite));
    }

    /** @param array{ok: bool, output: string}|null $result */
    private function view(?string $ran, ?array $result): Response
    {
        return $this->render('tests.html.twig', [
            'tab' => 'tests',
            'suites' => self::SUITES,
            'labRunning' => $this->lab->isRunning(),
            'activity' => $this->lab->activity(),
            'ran' => $ran,
            'result' => $result,
        ]);
    }
}
