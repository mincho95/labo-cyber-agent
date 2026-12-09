<?php

namespace App\Command;

use App\Service\Logs;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Le panel la fait aussi tout seul, au plus une fois par heure. */
#[AsCommand('app:purge', 'Purge les journaux et traces de runs plus vieux que LOG_RETENTION_DAYS jours')]
final class PurgeCommand
{
    public function __construct(private Logs $logs)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $r = $this->logs->purge();
        $io->success(\sprintf('%d octet(s) de journaux coupés, %d réflexion(s) et %d sortie(s) de commande vidées (plus de %d jours).',
            $r['files'], $r['steps'], $r['outputs'], $this->logs->days()));

        return 0;
    }
}
