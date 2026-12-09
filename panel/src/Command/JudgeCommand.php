<?php

namespace App\Command;

use App\Entity\Run;
use App\Service\Judge;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Cadence réduite : sans id, juge au plus --limit runs terminés et pas encore jugés. */
#[AsCommand('app:judge', 'Fait juger des runs par Claude Code headless')]
final class JudgeCommand
{
    public function __construct(private EntityManagerInterface $em, private Judge $judge)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument] ?int $id = null, #[Option] int $limit = 5): int
    {
        $runs = $id
            ? array_filter([$this->em->find(Run::class, $id)])
            : $this->em->createQuery('SELECT r FROM App\Entity\Run r WHERE r.durationSeconds IS NOT NULL AND r.judgeVerdict IS NULL ORDER BY r.id')
                ->setMaxResults($limit)->getResult();
        foreach ($runs as $run) {
            try {
                $this->judge->judge($run);
                $this->em->flush();
                $io->writeln("run $run->id : ".strtok($run->judgeVerdict, "\n"));
            } catch (\RuntimeException $e) {
                $io->error("run $run->id : ".$e->getMessage());
            }
        }

        return 0;
    }
}
