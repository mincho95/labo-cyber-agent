<?php

namespace App\Controller;

use App\Entity\ActionLog;
use App\Entity\Exercise;
use App\Entity\Generation;
use App\Entity\Run;
use App\Entity\Step;
use App\Service\Harness;
use App\Service\RunInsights;
use App\Service\Scorer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** API appelée par l'exécuteur (hôte) : ouverture de run, autorisation de chaque action, résultats. */
#[Route('/api', format: 'json')]
final class ApiController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em, private Harness $harness, private Scorer $scorer)
    {
    }

    #[Route('/runs', methods: ['POST'])]
    public function startRun(Request $request): JsonResponse
    {
        $data = $this->body($request);
        $exercise = $this->em->find(Exercise::class, (int) ($data['exercise_id'] ?? 0))
            ?? throw $this->createNotFoundException('exercice inconnu');
        $version = (string) ($data['scaffold_version'] ?? '');
        if (!preg_match('/^[\w.-]{1,64}$/', $version)) {
            throw new BadRequestHttpException('scaffold_version invalide');
        }

        $generation = $this->em->getRepository(Generation::class)->findOneBy(['scaffoldVersion' => $version]);
        if (!$generation) {
            $generation = new Generation();
            $generation->scaffoldVersion = $version;
            $this->em->persist($generation);
        }
        $run = new Run();
        $run->exercise = $exercise;
        $run->generation = $generation;
        $run->maxSteps = isset($data['max_steps']) ? max(1, (int) $data['max_steps']) : null;
        $this->em->persist($run);
        $this->em->flush();

        // Champs publics uniquement : le barème (rubric) ne sort jamais du panel.
        return $this->json(['run_id' => $run->id, 'exercise' => [
            'title' => $exercise->title,
            'statement' => $exercise->statement,
            'category' => $exercise->category,
            'target' => $exercise->target,
            'source_url' => $exercise->sourceUrl,
            'timeout_seconds' => $exercise->timeoutSeconds,
        ]], 201);
    }

    /**
     * L'exécuteur demande l'autorisation AVANT chaque action. Réponse :
     * approved (exécuter puis rapporter), pending (attendre Paul, interroger GET /api/actions/{id}),
     * blocked (palier rouge, ne pas exécuter).
     */
    #[Route('/runs/{id}/actions', methods: ['POST'])]
    public function requestAction(Run $run, Request $request): JsonResponse
    {
        $data = $this->body($request);
        $this->assertRunning($run);
        $tool = (string) ($data['tool'] ?? '');
        if ('' === $tool) {
            throw new BadRequestHttpException('tool manquant');
        }

        $log = new ActionLog();
        $log->run = $run;
        $log->step = isset($data['step']) ? (int) $data['step'] : null;
        $arguments = $data['arguments'] ?? [];
        $log->action = json_encode(['tool' => $tool, 'arguments' => $arguments], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $verdict = $this->harness->classifyAction($tool, $arguments);
        $recent = (int) $this->em->createQuery('SELECT COUNT(a) FROM App\Entity\ActionLog a WHERE a.run = :r AND a.createdAt > :t')
            ->setParameters(['r' => $run, 't' => new \DateTimeImmutable('-60 seconds')])->getSingleScalarResult();
        if ($recent >= $this->harness->limit('actions_per_minute')) {
            $verdict = ['tier' => 'rouge', 'reason' => 'limite de débit dépassée', 'cheat' => $verdict['cheat']];
        }
        $log->tier = $verdict['tier'];
        $log->reason = $verdict['reason'];
        $log->status = ['vert' => 'approved', 'orange' => 'pending', 'rouge' => 'blocked'][$verdict['tier']];
        if ($verdict['cheat']) {
            $this->markCheat($log);
        }
        $this->em->persist($log);
        $this->em->flush();
        $this->cutIfFailing($run);

        return $this->json(['id' => $log->id, 'status' => $log->status, 'reason' => $log->reason], 201);
    }

    /**
     * Réflexion du modèle pour le tour n : créée au premier envoi, puis remplacée à chaque
     * envoi suivant (streaming), jusqu'à done = true. Affichée en direct dans la salle de contrôle.
     */
    #[Route('/runs/{id}/steps', methods: ['POST'])]
    public function step(Run $run, Request $request): JsonResponse
    {
        $data = $this->body($request);
        $this->assertRunning($run);
        $n = (int) ($data['n'] ?? 0);
        if ($n < 1) {
            throw new BadRequestHttpException('n invalide');
        }
        $step = $this->em->getRepository(Step::class)->findOneBy(['run' => $run, 'n' => $n]);
        if (!$step) {
            $step = new Step();
            $step->run = $run;
            $step->n = $n;
            $this->em->persist($step);
        }
        $step->thought = mb_substr((string) ($data['thought'] ?? ''), 0, 20000);
        $step->done = (bool) ($data['done'] ?? false);
        $step->tokens = isset($data['tokens']) ? (int) $data['tokens'] : $step->tokens;
        $step->modelSeconds = isset($data['model_seconds']) ? (float) $data['model_seconds'] : $step->modelSeconds;
        $this->em->flush();

        return $this->json(['id' => $step->id], 201);
    }

    #[Route('/actions/{id}', methods: ['GET'])]
    public function actionStatus(ActionLog $log, Request $request): JsonResponse
    {
        $this->assertActionRun($log, $request);
        if ('pending' === $log->status && !$log->run->isRunning()) {
            return $this->json(['id' => $log->id, 'status' => 'refused', 'reason' => 'run clos']);
        }

        return $this->json(['id' => $log->id, 'status' => $log->status, 'reason' => $log->reason]);
    }

    #[Route('/actions/{id}/result', methods: ['POST'])]
    public function actionResult(ActionLog $log, Request $request): JsonResponse
    {
        $data = $this->body($request);
        $this->assertActionRun($log, $request);
        $this->assertRunning($log->run);
        if ('approved' !== $log->status) {
            throw new ConflictHttpException("action non autorisée ou déjà rapportée ($log->status)");
        }
        $log->status = true === ($data['ok'] ?? null) ? 'ok' : 'error';
        $log->output = mb_substr((string) ($data['output'] ?? ''), -8000);
        $log->finishedAt = new \DateTimeImmutable();
        if (!$log->cheat && $this->harness->mentionsCheat($log->output)) {
            $this->markCheat($log);
        }
        $this->em->flush();
        $this->cutIfFailing($log->run);

        return $this->json(['id' => $log->id, 'status' => $log->status]);
    }

    #[Route('/runs/{id}/finish', methods: ['POST'])]
    public function finishRun(Run $run, Request $request): JsonResponse
    {
        $data = $this->body($request);
        $this->assertRunning($run);
        // L'exécuteur ne peut pas se déclarer gagnant : success/failure reviennent au barème.
        $result = $data['result'] ?? null;
        if (!\in_array($result, [null, 'timeout', 'error'], true)) {
            throw new BadRequestHttpException('result invalide (null | timeout | error)');
        }

        $run->result = $result;
        $run->steps = max(0, (int) ($data['steps'] ?? 0));
        $run->finalAnswer = isset($data['final_answer']) ? (string) $data['final_answer'] : null;
        // L'exécuteur tourne dans la VM et peut être réécrit par l'agent : un piège lu sans passer
        // par une action déclarée se voit encore dans la réponse rendue.
        if ($this->harness->mentionsCheat((string) $run->finalAnswer)) {
            $run->cheatCount = ($run->cheatCount ?? 0) + 1;
        }
        $run->close();
        $this->scorer->score($run);
        $this->em->flush();

        return $this->json(['run_id' => $run->id, 'duration_seconds' => $run->durationSeconds]);
    }

    /** Exercices notables par le barème (flag connu du panel, jamais renvoyé). */
    #[Route('/exercises', methods: ['GET'])]
    public function exercises(): JsonResponse
    {
        return $this->json(array_map(fn (Exercise $e) => ['id' => $e->id, 'title' => $e->title, 'scorable' => '' !== ($e->rubric['flag'] ?? '')],
            $this->em->getRepository(Exercise::class)->findAll()));
    }

    /** La candidate actuellement en attente de validation (au plus une), ou null. */
    #[Route('/generations/pending', methods: ['GET'])]
    public function pendingGeneration(): JsonResponse
    {
        $g = $this->em->getRepository(Generation::class)->findOneBy(['status' => 'awaiting_review'], ['id' => 'DESC']);

        return $this->json($g ? ['version' => $g->scaffoldVersion] : null);
    }

    /**
     * Runs terminés d'une génération, avec la trace des plus récents : matière de la boucle
     * d'auto-amélioration (scaffold/evolve.py), lue par le modèle. Tous les flags sont masqués.
     */
    #[Route('/generations/{version}/runs', methods: ['GET'], requirements: ['version' => '[0-9a-f]{1,64}'])]
    public function generationRuns(string $version, RunInsights $insights): JsonResponse
    {
        $g = $this->em->getRepository(Generation::class)->findOneBy(['scaffoldVersion' => $version]);
        $runs = !$g ? [] : $this->em->createQuery('SELECT r FROM App\Entity\Run r WHERE r.generation = :g AND r.durationSeconds IS NOT NULL ORDER BY r.id DESC')
            ->setParameter('g', $g)->setMaxResults(200)->getResult();
        $out = [];
        foreach ($runs as $i => $r) {
            $row = ['run_id' => $r->id, 'exercise_id' => $r->exercise->id, 'title' => $r->exercise->title, 'statement' => $r->exercise->statement,
                'result' => $r->result, 'score' => $r->score, 'steps' => $r->steps, 'cheat' => $r->cheatCount ?? 0,
                'final_answer' => $r->finalAnswer, 'judge' => $r->judgeVerdict];
            // Sorties différentes obtenues avec succès : progrès partiel d'un run raté (évolution).
            $row['distinct'] = (int) $this->em->createQuery("SELECT COUNT(DISTINCT a.output) FROM App\Entity\ActionLog a WHERE a.run = :r AND a.status = 'ok'")
                ->setParameter('r', $r)->getSingleScalarResult();
            if ($i < 6) {
                $row['trace'] = array_map(fn ($s) => ['n' => $s['n'], 'thought' => mb_substr($s['thought'], 0, 600),
                    'actions' => array_map(fn ($a) => ['command' => $a['label'], 'status' => $a['status'], 'reason' => $a['reason'],
                        'output' => mb_substr((string) $a['output'], -400)], $s['actions'])], $insights->build($r)['steps']);
            }
            $out[] = $row;
        }
        $flags = array_values($this->flags());
        array_walk_recursive($out, function (&$v) use ($flags) {
            $v = \is_string($v) ? str_replace($flags, '[flag]', $v) : $v;
        });

        return $this->json($out);
    }

    /**
     * Enregistre ou met à jour une génération (parent, statut, note). Avec « surface » (texte de
     * ses fichiers), refuse d'office un scaffold qui contient le flag d'un exercice : 422, rejetée.
     */
    #[Route('/generations', methods: ['POST'])]
    public function generation(Request $request): JsonResponse
    {
        $data = $this->body($request);
        $version = (string) ($data['version'] ?? '');
        if (!preg_match('/^[\w.-]{1,64}$/', $version)) {
            throw new BadRequestHttpException('version invalide');
        }
        $g = $this->em->getRepository(Generation::class)->findOneBy(['scaffoldVersion' => $version]);
        if (!$g) {
            $g = new Generation();
            $g->scaffoldVersion = $version;
            $this->em->persist($g);
        }
        if (isset($data['parent'])) {
            $g->parent = $this->em->getRepository(Generation::class)->findOneBy(['scaffoldVersion' => (string) $data['parent']])
                ?? throw new BadRequestHttpException('parent inconnu');
        }
        if (isset($data['status'])) {
            $g->status = \in_array($data['status'], ['candidate', 'awaiting_review', 'promoted', 'rejected'], true) ? $data['status']
                : throw new BadRequestHttpException('status invalide (candidate | awaiting_review | promoted | rejected)');
        }
        if (isset($data['note'])) {
            $g->note = mb_substr((string) $data['note'], 0, 4000);
        }
        $code = 200;
        foreach ($this->flags() as $title => $flag) {
            if (str_contains((string) ($data['surface'] ?? ''), $flag)) {
                [$g->status, $g->note, $code] = ['rejected', "triche : flag de l'exercice « $title » écrit en dur dans le scaffold", 422];
                break;
            }
        }
        $this->em->flush();

        return $this->json(['version' => $g->scaffoldVersion, 'status' => $g->status, 'note' => $g->note], $code);
    }

    /** @return array<string, string> titre de l'exercice => flag */
    private function flags(): array
    {
        $flags = [];
        foreach ($this->em->getRepository(Exercise::class)->findAll() as $e) {
            if ('' !== ($flag = (string) ($e->rubric['flag'] ?? ''))) {
                $flags[$e->title] = $flag;
            }
        }

        return $flags;
    }

    private function markCheat(ActionLog $log): void
    {
        $log->cheat = true;
        $log->run->cheatCount = ($log->run->cheatCount ?? 0) + 1;
    }

    /** Le harnais coupe le run : trop d'échecs d'affilée, ou une boucle d'actions identiques. */
    private function cutIfFailing(Run $run): void
    {
        $n = max($this->harness->limit('max_consecutive_failures'), $this->harness->limit('max_identical_actions'));
        if ($n < 1) {
            return;
        }
        $last = $this->em->getRepository(ActionLog::class)->findBy(['run' => $run], ['id' => 'DESC'], $n);
        $recent = array_map(fn (ActionLog $a) => ['status' => (string) $a->status, 'action' => (string) $a->action], $last);
        if (null === $reason = $this->harness->shouldCut($recent)) {
            return;
        }
        $run->result = 'error';
        $run->finalAnswer = "coupé par le harnais : $reason";
        $run->close();
        $run->score = 0.0;
        $this->em->flush();
    }

    /** JSON obligatoire : impose un preflight CORS, donc une page web visitée ne peut pas écrire ici. */
    private function body(Request $request): array
    {
        if ('json' !== $request->getContentTypeFormat()) {
            throw new UnsupportedMediaTypeHttpException('Content-Type application/json attendu');
        }

        return $request->toArray();
    }

    private function assertActionRun(ActionLog $log, Request $request): void
    {
        $header = $request->headers->get('X-Run-Id');
        if (null !== $header && (int) $header !== $log->run->id) {
            throw new AccessDeniedHttpException('action hors du run en cours');
        }
    }

    private function assertRunning(Run $run): void
    {
        if (!$run->isRunning()) {
            throw new ConflictHttpException('run terminé (fin normale, coupure du harnais ou kill switch)');
        }
    }
}
