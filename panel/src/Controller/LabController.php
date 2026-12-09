<?php

namespace App\Controller;

use App\Entity\ActionLog;
use App\Entity\Exercise;
use App\Entity\Generation;
use App\Entity\Run;
use App\Service\Lab;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/lab')]
final class LabController extends AbstractController
{
    public const ACTIVITY = ['run' => 'runs manuels', 'eval' => 'évaluation', 'evolve' => "boucle d'auto-amélioration"];

    public function __construct(private Lab $lab, private EntityManagerInterface $em)
    {
    }

    #[Route('/start', name: 'lab_start', methods: ['POST'])]
    public function start(Request $request): RedirectResponse
    {
        $this->checkCsrf($request);
        if ($this->lab->isRunning()) {
            $this->addFlash('error', 'Le labo tourne déjà.');
        } else {
            $this->lab->start();
            $this->addFlash('ok', 'Démarrage du labo lancé : VM, puis modèle (une à deux minutes).');
        }

        return $this->back($request);
    }

    #[Route('/stop', name: 'lab_stop', methods: ['POST'])]
    public function stop(Request $request): RedirectResponse
    {
        $this->checkCsrf($request);
        $this->lab->stop();
        $this->addFlash('ok', 'Arrêt du labo et restauration de la domotique lancés.');

        return $this->back($request);
    }

    /** Valide (approve) ou refuse (refuse) une action orange de la file d'attente. */
    #[Route('/actions/{id}/{decision}', name: 'action_decide', requirements: ['decision' => 'approve|refuse'], methods: ['POST'])]
    public function decide(ActionLog $log, string $decision, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        $this->checkCsrf($request);
        if ('pending' !== $log->status || !$log->run->isRunning()) {
            $this->addFlash('error', "Action #$log->id déjà traitée ou run terminé.");
        } else {
            $log->status = 'approve' === $decision ? 'approved' : 'refused';
            $em->flush();
            $this->addFlash('ok', "Action #$log->id ".('approve' === $decision ? 'validée' : 'refusée').'.');
        }

        return $this->back($request);
    }

    /** Kill switch : clôt tous les runs en cours puis remet la VM agent dans son état propre. */
    #[Route('/kill', name: 'lab_kill', methods: ['POST'])]
    public function kill(Request $request, EntityManagerInterface $em): RedirectResponse
    {
        $this->checkCsrf($request);
        foreach ($em->getRepository(Run::class)->findBy(['durationSeconds' => null]) as $run) {
            $run->result = 'killed';
            $run->score = 0.0;
            $run->close();
        }
        $em->flush();
        $this->lab->killSwitch();
        $this->addFlash('ok', 'Kill switch déclenché : runs clos, VM agent en cours de remise à zéro.');

        return $this->back($request);
    }

    /** Runs manuels, évaluation, boucle : une seule chose à la fois dans la VM agent. */
    #[Route('/launch/{what}', name: 'lab_launch', requirements: ['what' => 'run|eval|evolve'], methods: ['POST'])]
    public function launch(string $what, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        $this->checkCsrf($request);
        $in = $request->request;
        if (null !== $busy = $this->lab->activity()) {
            $this->addFlash('error', 'La VM agent est déjà occupée ('.self::ACTIVITY[$busy].') : attends la fin ou utilise le kill switch.');

            return $this->redirectToRoute('live');
        }
        if ('run' === $what) {
            $exercise = $em->find(Exercise::class, $in->getInt('exercise')) ?? throw $this->createNotFoundException();
            $n = max(1, min(20, $in->getInt('n', 1)));
            $this->lab->run($exercise->id, $n);
            $this->addFlash('ok', "$n run(s) de « $exercise->title » lancé(s).");
        } elseif ('eval' === $what) {
            $this->lab->evaluate($in->getInt('repeats', 2));
            $this->addFlash('ok', 'Évaluation de la génération en place lancée.');
        } else {
            $exercise = $em->find(Exercise::class, $in->getInt('exercise')) ?? throw $this->createNotFoundException();
            if ('' === ($exercise->rubric['flag'] ?? '')) {
                $this->addFlash('error', "« $exercise->title » n'a pas de flag : impossible de comparer les versions.");

                return $this->redirectToRoute('launch');
            }
            $this->lab->evolve($in->getInt('repeats', 4), $exercise->id);
            $this->addFlash('ok', "Boucle d'auto-amélioration lancée sur « $exercise->title » (en continu, jusqu'à l'arrêt).");
        }

        return $this->redirectToRoute('live');
    }

    /** Arrêt propre de la boucle d'auto-amélioration (prend effet entre deux itérations). */
    #[Route('/loop/stop', name: 'lab_loop_stop', methods: ['POST'])]
    public function stopLoop(Request $request): RedirectResponse
    {
        $this->checkCsrf($request);
        if ('evolve' === $this->lab->activity()) {
            $this->lab->stopLoop();
            $this->addFlash('ok', "Arrêt de la boucle demandé : elle s'arrêtera à la fin de l'itération en cours.");
        } else {
            $this->addFlash('error', "Aucune boucle d'auto-amélioration en cours.");
        }

        return $this->redirectToRoute('live');
    }

    #[Route('/rollback', name: 'lab_rollback', methods: ['POST'])]
    public function rollback(Request $request): RedirectResponse
    {
        $this->checkCsrf($request);
        $version = (string) $request->request->get('version');
        if (null !== $this->lab->activity()) {
            $this->addFlash('error', 'Impossible pendant un run, une évaluation ou la boucle.');
        } elseif ($this->lab->rollback($version)) {
            $this->addFlash('ok', "Génération $version remise en place dans scaffold/.");
        } else {
            $this->addFlash('error', "Retour arrière vers $version impossible (pas d'archive ?).");
        }

        return $this->redirectToRoute('generations');
    }

    /**
     * Valide une candidate retenue par la boucle (awaiting_review) : met sa surface archivée
     * dans scaffold/. Volontairement autorisé pendant la boucle — elle n'écrit jamais scaffold/
     * (seules des lectures), donc cette copie ne la bloque pas ; elle repart de la nouvelle
     * génération à l'itération suivante.
     * ponytail: copie non transactionnelle vs lecture de la boucle ; fenêtre de quelques ms par
     * itération de plusieurs minutes, au pire une itération sautée (relancée) — pas de verrou.
     */
    #[Route('/promote', name: 'lab_promote', methods: ['POST'])]
    public function promote(Request $request): RedirectResponse
    {
        $this->checkCsrf($request);
        $version = (string) $request->request->get('version');
        $g = $this->em->getRepository(Generation::class)->findOneBy(['scaffoldVersion' => $version]);
        if (!$g || 'awaiting_review' !== $g->status) {
            $this->addFlash('error', "Génération $version non en attente de validation.");
        } elseif ($this->lab->rollback($version)) {
            $g->status = 'promoted';
            $this->em->flush();
            $this->addFlash('ok', "Génération $version validée et mise en place. La boucle repartira de là.");
        } else {
            $this->addFlash('error', "Mise en place de $version impossible (archive absente ?).");
        }

        return $this->redirectToRoute('generations');
    }

    #[Route('/runs/{id}/judge', name: 'run_judge', methods: ['POST'])]
    public function judge(Run $run, Request $request): RedirectResponse
    {
        $this->checkCsrf($request);
        $this->lab->judge($run->id);
        $this->addFlash('ok', "Jugement du run #$run->id lancé en arrière-plan.");

        return $this->redirectToRoute('run_show', ['id' => $run->id]);
    }

    /** Retour à la page d'où vient le formulaire (même hôte seulement). */
    private function back(Request $request): RedirectResponse
    {
        $ref = (string) $request->headers->get('referer');

        return $this->redirect(str_starts_with($ref, $request->getSchemeAndHttpHost().'/') ? $ref : $this->generateUrl('dashboard'));
    }

    /** Ces boutons coupent la domotique : une page web tierce ne doit pas pouvoir les déclencher. */
    private function checkCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw new AccessDeniedHttpException('Jeton CSRF invalide.');
        }
    }
}
