<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Journaux du labo (logs/*) et traces détaillées des runs, gardés LOG_RETENTION_DAYS jours (7 par défaut).
 *
 * Les fichiers de logs/ sont écrits en ajout par des processus qu'on ne contrôle pas tous (serveur MLX,
 * php -S…) et n'ont pas tous des dates par ligne : à chaque purge on note leur taille ; tout ce qui
 * précède une taille notée il y a plus de N jours est plus vieux que N jours, et on le coupe (sur place,
 * même inode : les écrivains en ajout continuent d'écrire à la fin). Les journaux Symfony tournent
 * d'eux-mêmes (monolog rotating_file, 7 fichiers). En base, la réflexion des étapes et la sortie des
 * commandes sont vidées ; le bilan des runs (résultat, score, étapes, juge) reste pour les statistiques.
 */
final class Logs
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/..')] private string $root,
        #[Autowire('%env(int:LOG_RETENTION_DAYS)%')] private int $days,
        private EntityManagerInterface $em,
    ) {
    }

    public function days(): int
    {
        return max(1, $this->days);
    }

    /** @return array<string, string> nom affiché => chemin */
    public function files(): array
    {
        $files = [];
        foreach (glob("$this->root/logs/*") ?: [] as $f) {
            if (is_file($f)) {
                $files[basename($f)] = $f;
            }
        }
        $symfony = glob("$this->root/panel/var/log/*.log") ?: [];
        usort($symfony, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        if ($symfony) {
            $files['panel (Symfony)'] = $symfony[0];
        }

        return $files;
    }

    /** Dernières lignes d'un fichier, sans tout lire. */
    public function tail(string $path, int $lines = 400): array
    {
        $size = (int) @filesize($path);
        $chunk = (string) @file_get_contents($path, false, null, max(0, $size - 256 * 1024));
        $out = explode("\n", rtrim($chunk, "\n"));

        return '' === $chunk ? [] : \array_slice($out, -$lines);
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function purgeHourly(): void
    {
        if (time() - (int) @filemtime($this->state()) > 3600) {
            $this->purge();
        }
    }

    /** @return array{files: int, steps: int, outputs: int} octets coupés, étapes et sorties vidées */
    public function purge(?int $now = null): array
    {
        $now ??= time();
        $cutBytes = $this->purgeFiles($now);
        $since = new \DateTimeImmutable('@'.($now - 86400 * $this->days()));
        $steps = $this->em->createQuery("UPDATE App\Entity\Step s SET s.thought = '' WHERE s.createdAt < :c AND s.thought <> ''")
            ->setParameter('c', $since)->execute();
        $outputs = $this->em->createQuery("UPDATE App\Entity\ActionLog a SET a.output = NULL WHERE a.createdAt < :c AND a.output IS NOT NULL AND a.cheat = false AND (a.tier IS NULL OR a.tier <> 'rouge')")
            ->setParameter('c', $since)->execute();

        return ['files' => $cutBytes, 'steps' => $steps, 'outputs' => $outputs];
    }

    /** Coupe dans logs/* ce qui a plus de N jours ; renvoie le nombre d'octets coupés. */
    public function purgeFiles(int $now): int
    {
        @mkdir(\dirname($this->state()), 0o777, true);
        $lock = fopen($this->state().'.lock', 'c+');
        if (false !== $lock) {
            flock($lock, \LOCK_EX);
        }
        try {
            $cutoff = $now - 86400 * $this->days();
            $state = json_decode((string) @file_get_contents($this->state()), true) ?: [];
            $next = [];
            $cutBytes = 0;
            foreach (glob("$this->root/logs/*") ?: [] as $f) {
                if (!is_file($f)) {
                    continue;
                }
                $name = basename($f);
                clearstatcache(true, $f);
                $size = filesize($f);
                $marks = $state[$name] ?? [];
                if ($marks && end($marks)[1] > $size) {
                    $marks = [];  // fichier vidé ou remplacé par autre chose : on repart de zéro
                }
                $old = array_filter($marks, fn ($m) => $m[0] <= $cutoff);
                if ($old && ($cut = end($old)[1]) > 0) {
                    $fp = fopen($f, 'c+b');
                    if (false !== $fp) {
                        flock($fp, \LOCK_EX);
                        try {
                            $data = (string) stream_get_contents($fp);
                            $size = $len = \strlen($data);
                            if ($cut <= $len) {
                                $nl = strpos($data, "\n", $cut - 1);  // coupe en fin de ligne
                                $cut = false === $nl ? $len : $nl + 1;
                                rewind($fp);
                                ftruncate($fp, 0);
                                fwrite($fp, substr($data, $cut));
                                fflush($fp);
                                $cutBytes += $cut;
                                $size = $len - $cut;
                                $marks = array_map(fn ($m) => [$m[0], max(0, $m[1] - $cut)], array_values(array_filter($marks, fn ($m) => $m[0] > $cutoff)));
                            }
                        } finally {
                            flock($fp, \LOCK_UN);
                            fclose($fp);
                        }
                    }
                }
                $marks[] = [$now, $size];
                $next[$name] = $marks;
            }
            file_put_contents($this->state(), json_encode($next));

            return $cutBytes;
        } finally {
            if (false !== $lock) {
                flock($lock, \LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function state(): string
    {
        return "$this->root/var/lab/retention.json";
    }
}
