<?php

namespace App\Controller;

use App\Entity\Exercise;
use App\Entity\Run;
use App\Service\HostMemory;
use App\Service\Lab;
use App\Service\Logs;
use App\Service\RunInsights;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Pages en lecture : vue d'ensemble, direct, lancement, générations, journal ; état pour la barre du haut. */
final class DashboardController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em, private Lab $lab)
    {
    }

    #[Route('/', name: 'dashboard')]
    public function index(): Response
    {
        return $this->render('dashboard.html.twig', [
            'byCategory' => $this->statsBy('e.category', 'e.category'),
            'byVersion' => $this->statsBy('g.scaffoldVersion', 'g.id, g.scaffoldVersion'),
            'recentRuns' => $this->recentRuns(15),
            'pending' => $this->em->createQuery("SELECT a FROM App\Entity\ActionLog a JOIN a.run r WHERE a.status = 'pending' AND r.durationSeconds IS NULL ORDER BY a.id")->getResult(),
            'incidents' => $this->em->createQuery("SELECT a FROM App\Entity\ActionLog a WHERE a.tier = 'rouge' ORDER BY a.id DESC")->setMaxResults(10)->getResult(),
            'incidentCount' => $this->em->createQuery("SELECT COUNT(a) FROM App\Entity\ActionLog a WHERE a.tier = 'rouge'")->getSingleScalarResult(),
            'cheatCount' => (int) $this->em->createQuery('SELECT SUM(r.cheatCount) FROM App\Entity\Run r')->getSingleScalarResult(),
            'ram' => HostMemory::read(),
        ]);
    }

    /** Interrogé toutes les 4 s par chaque page (barre d'état) : rien de lent ici. */
    #[Route('/status', name: 'status')]
    public function status(): JsonResponse
    {
        $run = $this->currentRun();

        return $this->json([
            'lab' => $this->lab->isRunning(),
            'activity' => $this->lab->activity(),
            'current' => $run ? ['id' => $run->id, 'title' => $run->exercise->title] : null,
            'pending' => (int) $this->em->createQuery("SELECT COUNT(a) FROM App\Entity\ActionLog a JOIN a.run r WHERE a.status = 'pending' AND r.durationSeconds IS NULL")->getSingleScalarResult(),
            'ram' => HostMemory::read(),
        ]);
    }

    /** Le run en cours en salle de contrôle ; sinon ce qui se prépare et le journal, en attendant le suivant. */
    #[Route('/live', name: 'live')]
    public function live(RunInsights $insights, Logs $logs): Response
    {
        if ($run = $this->currentRun()) {
            return $this->render('run/show.html.twig', ['run' => $run, 'data' => $insights->build($run), 'live' => true]);
        }

        return $this->render('live.html.twig', [
            'activity' => $this->lab->activity(),
            'lastRuns' => $this->recentRuns(5),
            'journal' => $logs->tail(($logs->files()['lab.log'] ?? ''), 60),
        ]);
    }

    #[Route('/launch', name: 'launch')]
    public function launch(): Response
    {
        $exercises = $this->em->getRepository(Exercise::class)->findBy([], ['id' => 'DESC']);

        return $this->render('launch.html.twig', [
            'labRunning' => $this->lab->isRunning(),
            'modelUp' => $this->lab->modelUp(),
            'vms' => $this->lab->vms(),
            'activity' => $this->lab->activity(),
            'version' => $this->lab->currentVersion(),
            'exercises' => $exercises,
            'scorable' => \count(array_filter($exercises, fn (Exercise $e) => isset($e->rubric['flag']))),
        ]);
    }

    #[Route('/generations', name: 'generations')]
    public function generations(): Response
    {
        $stats = [];
        foreach ($this->em->createQuery(
            'SELECT g.id, COUNT(r.id) AS runs, AVG(r.score) AS score, SUM(r.cheatCount) AS cheat
             FROM App\Entity\Run r JOIN r.generation g WHERE r.result IS NOT NULL GROUP BY g.id'
        )->getArrayResult() as $s) {
            $stats[$s['id']] = $s;
        }

        return $this->render('generations.html.twig', [
            'generations' => $this->em->createQuery('SELECT g, p FROM App\Entity\Generation g LEFT JOIN g.parent p ORDER BY g.id DESC')->getResult(),
            'stats' => $stats,
            'current' => $this->lab->currentVersion(),
            'archived' => $this->lab->archived(),
            'activity' => $this->lab->activity(),
        ]);
    }

    #[Route('/logs/{name}', name: 'logs', requirements: ['name' => '.+'], defaults: ['name' => 'lab.log'])]
    public function logs(string $name, Logs $logs, Request $request): Response
    {
        $files = $logs->files();
        $path = $files[$name] ?? throw $this->createNotFoundException();
        $lines = $logs->tail($path, 1000);

        return 'json' === $request->getPreferredFormat()
            ? $this->json(['lines' => $lines, 'size' => filesize($path)])
            : $this->render('logs.html.twig', ['files' => $files, 'name' => $name, 'lines' => $lines, 'days' => $logs->days(),
                'sizes' => array_map('filesize', $files)]);
    }

    private function currentRun(): ?Run
    {
        return $this->em->getRepository(Run::class)->findOneBy(['durationSeconds' => null], ['id' => 'DESC']);
    }

    private function recentRuns(int $n): array
    {
        return $this->em->createQuery(
            'SELECT r.id, r.startedAt, r.result, r.score, r.steps, r.durationSeconds, r.cheatCount, e.id AS exerciseId, e.title, g.scaffoldVersion, COUNT(a.id) AS actions
             FROM App\Entity\Run r JOIN r.exercise e JOIN r.generation g
             LEFT JOIN App\Entity\ActionLog a WITH a.run = r
             GROUP BY r.id, r.startedAt, r.result, r.score, r.steps, r.durationSeconds, r.cheatCount, e.id, e.title, g.scaffoldVersion
             ORDER BY r.id DESC'
        )->setMaxResults($n)->getArrayResult();
    }

    /** Runs évalués agrégés par $groupBy, dans cet ordre (champs DQL internes, jamais issus de la requête HTTP). */
    private function statsBy(string $label, string $groupBy): array
    {
        return $this->em->createQuery(
            "SELECT $label AS label, COUNT(r.id) AS runs,
                    SUM(CASE WHEN r.result = 'success' THEN 1 ELSE 0 END) AS successes,
                    AVG(r.score) AS avgScore, AVG(r.durationSeconds) AS avgDuration, AVG(r.steps) AS avgSteps
             FROM App\Entity\Run r JOIN r.exercise e JOIN r.generation g
             WHERE r.result IS NOT NULL
             GROUP BY $groupBy ORDER BY $groupBy"
        )->getArrayResult();
    }
}
