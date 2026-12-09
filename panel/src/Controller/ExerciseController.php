<?php

namespace App\Controller;

use App\Entity\Exercise;
use App\Entity\Run;
use App\Form\ExerciseType;
use App\Service\Harness;
use App\Service\Lab;
use Symfony\Component\Form\FormError;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;

#[Route('/exercises')]
final class ExerciseController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%/var/uploads')] private string $uploadDir,
    ) {
    }

    #[Route('', name: 'exercise_index', methods: ['GET'])]
    public function index(Lab $lab): Response
    {
        $stats = [];
        foreach ($this->em->createQuery(
            'SELECT IDENTITY(r.exercise) AS id, COUNT(r.id) AS runs, MAX(r.score) AS best, AVG(r.score) AS avg, MAX(r.startedAt) AS last
             FROM App\Entity\Run r GROUP BY r.exercise'
        )->getArrayResult() as $s) {
            $stats[$s['id']] = $s;
        }

        return $this->render('exercise/index.html.twig', [
            'exercises' => $this->em->getRepository(Exercise::class)->findBy([], ['id' => 'DESC']),
            'stats' => $stats,
            'busy' => $lab->activity(),
        ]);
    }

    #[Route('/new', name: 'exercise_new', methods: ['GET', 'POST'])]
    public function new(Request $request, Harness $harness): Response
    {
        $exercise = new Exercise();
        $form = $this->createForm(ExerciseType::class, $exercise)->handleRequest($request);
        $exercise->target = trim($exercise->target);
        if ($form->isSubmitted() && '' !== $exercise->target) {
            // Un nom d'hôte nu (« exemple.fr ») n'est pas reconnu comme cible dans un texte libre : on le lit comme une URL.
            $targetUrl = preg_match('#^[a-z][\w+.-]*://#i', $exercise->target) ? $exercise->target : "http://$exercise->target";
            $host = parse_url($targetUrl, \PHP_URL_HOST);
            $verdict = $harness->classify($targetUrl);
            if (!\is_string($host) || '' === $host) {
                $form->get('target')->addError(new FormError('Cible invalide : hôte attendu.'));
            } elseif ('rouge' === $verdict['tier']) {
                $form->get('target')->addError(new FormError('Cible refusée par le harnais : '.$verdict['reason']));
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if ('' !== $flag = trim((string) $form->get('flag')->getData())) {
                $exercise->rubric = ['flag' => $flag];
            }
            $this->em->persist($exercise);
            $this->em->flush();

            /** @var UploadedFile|null $file */
            if ($file = $form->get('file')->getData()) {
                $name = (new AsciiSlugger())->slug(pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME)).'.'.($file->getClientOriginalExtension() ?: 'bin');
                $file->move("$this->uploadDir/exercise-$exercise->id", $name);
                $exercise->attachment = $name;
                $this->em->flush();
            }

            return $this->redirectToRoute('exercise_show', ['id' => $exercise->id]);
        }

        return $this->render('exercise/new.html.twig', ['form' => $form]);
    }

    #[Route('/{id}', name: 'exercise_show', methods: ['GET'])]
    public function show(Exercise $exercise, Lab $lab): Response
    {
        return $this->render('exercise/show.html.twig', [
            'exercise' => $exercise,
            'busy' => $lab->activity(),
            'runs' => $this->em->getRepository(Run::class)->findBy(['exercise' => $exercise], ['id' => 'DESC']),
        ]);
    }

    /** Toujours servi en téléchargement : le navigateur n'interprète jamais le fichier. */
    #[Route('/{id}/attachment', name: 'exercise_attachment', methods: ['GET'])]
    public function attachment(Exercise $exercise): BinaryFileResponse
    {
        if (null === $exercise->attachment) {
            throw $this->createNotFoundException();
        }

        return $this->file("$this->uploadDir/exercise-$exercise->id/$exercise->attachment", null, ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }
}
