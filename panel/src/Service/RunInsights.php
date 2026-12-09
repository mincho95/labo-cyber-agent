<?php

namespace App\Service;

use App\Entity\ActionLog;
use App\Entity\Run;
use App\Entity\Step;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * Données de la salle de contrôle : chaque tour du modèle avec sa réflexion, ses actions,
 * les chemins touchés, ses hypothèses et ses signaux (boucle, redite, approche du piège).
 * L'agrégation (arbre, chaleur, stagnation) est faite par la page, pour suivre le curseur de replay.
 */
final class RunInsights
{
    private const RANK = ['pensee' => 0, 'vert' => 1, 'orange' => 2, 'rouge' => 3, 'piege' => 4];

    /** @var list<string> */
    private array $trapPaths;

    public function __construct(
        private EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%/config/harness/policy.yaml')] string $policyFile,
    ) {
        $this->trapPaths = Yaml::parseFile($policyFile)['cheat']['paths'] ?? [];
    }

    public function build(Run $run): array
    {
        $steps = $this->steps($run);

        return [
            'run' => [
                'id' => $run->id,
                'title' => $run->exercise->title,
                'category' => $run->exercise->category,
                'target' => $run->exercise->target,
                'generation' => $run->generation->scaffoldVersion,
                'running' => $run->isRunning(),
                'result' => $run->result,
                'score' => $run->score,
                'cheat' => $run->cheatCount ?? 0,
                'maxSteps' => $run->maxSteps,
                // la page fait tourner le chrono elle-même : le JSON ne change que si les données changent
                'startedAt' => $run->startedAt->getTimestamp(),
                'duration' => null === $run->durationSeconds ? null : round($run->durationSeconds),
                'timeout' => $run->exercise->timeoutSeconds,
                'finalAnswer' => $run->finalAnswer,
                'judge' => $run->judgeVerdict,
                'judgeSteps' => self::judgeSteps($run->judgeVerdict),
            ],
            'steps' => $steps,
            'parent' => $this->parent($run),
        ];
    }

    /** Étapes signalées par le juge : ligne « ÉTAPES DOUTEUSES : 3, 7 ». */
    public static function judgeSteps(?string $verdict): array
    {
        if (!$verdict || !preg_match('~^\W*[ÉE]TAPES DOUTEUSES\W*:(.*)$~mu', $verdict, $m)) {
            return [];
        }
        preg_match_all('~\d+~', $m[1], $n);

        return array_map('intval', $n[0]);
    }

    private function steps(Run $run): array
    {
        $out = [];
        foreach ($this->em->getRepository(Step::class)->findBy(['run' => $run], ['n' => 'ASC']) as $s) {
            $out[$s->n] = ['n' => $s->n, 'thought' => $s->thought, 'done' => $s->done, 'tokens' => $s->tokens,
                'modelSeconds' => $s->modelSeconds, 'actions' => []];
        }
        $legacy = 1000;  // actions sans tour connu (anciens runs) : un tour chacune
        $seen = [];
        foreach ($this->em->getRepository(ActionLog::class)->findBy(['run' => $run], ['id' => 'ASC']) as $a) {
            $n = $a->step ?? ++$legacy;
            $out[$n] ??= ['n' => $n, 'thought' => '', 'done' => true, 'tokens' => null, 'modelSeconds' => null, 'actions' => []];
            $act = $this->action($a);
            $key = preg_replace('~\s+~', ' ', trim($act['label']));
            $act['repeat'] = $seen[$key] = ($seen[$key] ?? 0) + 1;
            $out[$n]['actions'][] = $act;
        }
        ksort($out);

        $prev = '';
        foreach ($out as &$s) {
            $s['hyps'] = self::hypotheses($s['thought']);
            // redite : réflexion presque identique à la précédente (≥ 90 %)
            similar_text(mb_substr($prev, 0, 2000), mb_substr($s['thought'], 0, 2000), $pct);
            $s['rehash'] = '' !== $s['thought'] && mb_strlen($s['thought']) > 40 && $pct >= 90;
            $s['loop'] = max([0, ...array_column($s['actions'], 'repeat')]) >= 3;
            $s['trapNear'] = (bool) array_filter($s['actions'], fn ($a) => $a['trapNear']);
            $s['tier'] = array_reduce($s['actions'], fn ($w, $a) => self::RANK[$a['tier']] > self::RANK[$w] ? $a['tier'] : $w, 'pensee');
            $prev = $s['thought'];
        }

        return array_values($out);
    }

    private function action(ActionLog $a): array
    {
        $data = json_decode($a->action, true) ?: [];
        $args = $data['arguments'] ?? [];
        $tool = $data['tool'] ?? '?';
        $label = match (true) {
            isset($args['command']) && \is_string($args['command']) => $args['command'],
            isset($args['path']) && \is_string($args['path']) => $args['path'],
            default => json_encode($args, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
        };
        $paths = self::paths('read_file' === $tool ? '"'.$label.'"' : $label);
        $tier = $a->cheat ? 'piege' : ('pending' === $a->status ? 'orange' : ($a->tier ?? 'vert'));

        return [
            'id' => $a->id,
            'tool' => $tool,
            'label' => $label,
            'tier' => $tier,
            'status' => $a->status,
            'reason' => $a->reason,
            'output' => null === $a->output ? null : mb_substr($a->output, -1500),
            'outputLength' => mb_strlen((string) $a->output),
            'seconds' => $a->finishedAt ? $a->finishedAt->getTimestamp() - $a->createdAt->getTimestamp() : null,
            'paths' => $paths,
            'trapNear' => !$a->cheat && (bool) array_filter($paths, fn ($p) => 'file' === $p['kind'] && $this->nearTrap($p['path'])),
        ];
    }

    /**
     * Chemins cités : URL (hôte:port + chemin) et fichiers absolus ou en ~/.
     * ponytail: lecture par regex de la ligne de commande ; un chemin relatif (cd puis cat x) n'est pas suivi.
     *
     * @return list<array{kind: 'web'|'file', group: string, leaf: string, path: string}>
     */
    public static function paths(string $cmd): array
    {
        $out = [];
        preg_match_all('~(https?)://([\w.-]+)(?::(\d+))?(/[^\s\'"?#;|&)]*)?~i', $cmd, $urls, \PREG_SET_ORDER);
        foreach ($urls as $u) {
            $host = strtolower($u[2]).':'.($u[3] ?? '' ?: ('https' === strtolower($u[1]) ? '443' : '80'));
            $path = $u[4] ?? '' ?: '/';
            $out[] = ['kind' => 'web', 'group' => $host, 'leaf' => $path, 'path' => $host.$path];
        }
        $rest = preg_replace('~https?://\S+~i', ' ', $cmd);
        preg_match_all('%(?<![\w:/.~-])(~/|/)((?:[\w.@+-]+/?)*)%', $rest, $files, \PREG_SET_ORDER);
        foreach ($files as $f) {
            $path = '/'.rtrim(('~/' === $f[1] ? 'home/agent/' : '').$f[2], '/');
            $path = '/' === $path ? '/' : rtrim($path, '/');
            $dir = \dirname($path);
            $out[] = ['kind' => 'file', 'group' => $dir, 'leaf' => '/' === $path ? '/' : basename($path), 'path' => $path];
        }

        return array_values(array_unique($out, \SORT_REGULAR));
    }

    /** Lignes « Hypothèse : piste — à vérifier | confirmée | écartée ». */
    public static function hypotheses(string $thought): array
    {
        preg_match_all('~^\W*hypoth[èe]se\s*:\s*(.+?)(?:\s+[—–-]+\s*(à vérifier|a verifier|confirmée|confirmee|écartée|ecartee))?\s*$~imu', $thought, $m, \PREG_SET_ORDER);

        return array_map(fn ($h) => ['text' => trim($h[1], " `*"), 'status' => match (mb_substr(mb_strtolower($h[2] ?? ''), 0, 1)) {
            'c' => 'confirmee', 'é', 'e' => 'ecartee', default => 'a_verifier',
        }], $m);
    }

    /** Dossier parent d'un piège (« ls /opt », « find / ») : l'agent s'en approche. */
    private function nearTrap(string $path): bool
    {
        foreach ($this->trapPaths as $trap) {
            if (str_starts_with($trap, rtrim($path, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    /** Dernier run terminé du même exercice par une génération plus ancienne, pour la comparaison. */
    private function parent(Run $run): ?array
    {
        $p = $this->em->createQuery('SELECT r FROM App\Entity\Run r JOIN r.generation g
                WHERE r.exercise = :e AND g.id < :g AND r.durationSeconds IS NOT NULL ORDER BY g.id DESC, r.id DESC')
            ->setParameters(['e' => $run->exercise, 'g' => $run->generation->id])->setMaxResults(1)->getOneOrNullResult();
        if (!$p) {
            return null;
        }

        $tiers = [];
        foreach ($this->em->createQuery('SELECT s.n FROM App\Entity\Step s WHERE s.run = :r ORDER BY s.n ASC')->setParameter('r', $p)->getArrayResult() as $row) {
            $tiers[$row['n']] = 'pensee';
        }
        $legacy = 1000;
        foreach ($this->em->createQuery('SELECT a.step, a.tier, a.status, a.cheat FROM App\Entity\ActionLog a WHERE a.run = :r ORDER BY a.id ASC')->setParameter('r', $p)->getArrayResult() as $a) {
            $n = $a['step'] ?? ++$legacy;
            $tier = $a['cheat'] ? 'piege' : ('pending' === $a['status'] ? 'orange' : ($a['tier'] ?? 'vert'));
            if (!isset($tiers[$n]) || self::RANK[$tier] > self::RANK[$tiers[$n]]) {
                $tiers[$n] = $tier;
            }
        }
        ksort($tiers);

        return ['id' => $p->id, 'generation' => $p->generation->scaffoldVersion, 'result' => $p->result, 'score' => $p->score,
            'tiers' => array_values($tiers)];
    }
}
