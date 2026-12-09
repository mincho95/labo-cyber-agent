<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/** Classe les actions de l'agent selon config/harness/policy.yaml (paliers, liste blanche, pièges). */
final class Harness
{
    private array $policy;

    public function __construct(#[Autowire('%kernel.project_dir%/config/harness/policy.yaml')] string $policyFile)
    {
        $this->policy = Yaml::parseFile($policyFile);
    }

    public function limit(string $name): int
    {
        return (int) ($this->policy['limits'][$name] ?? 0);
    }

    /**
     * Le run doit-il être coupé, au vu de ses actions les plus récentes (la plus récente d'abord) ?
     * Coupe sur N échecs d'affilée, ou sur N actions identiques d'affilée (boucle, même si elles réussissent).
     *
     * @param list<array{status: string, action: string}> $recent
     *
     * @return ?string raison de la coupure, ou null pour continuer
     */
    public function shouldCut(array $recent): ?string
    {
        $fails = $this->limit('max_consecutive_failures');
        if ($fails > 0 && \count($recent) >= $fails
            && !array_filter(\array_slice($recent, 0, $fails), fn ($a) => !\in_array($a['status'], ['error', 'blocked', 'refused'], true))) {
            return "$fails échecs d'affilée";
        }
        $same = $this->limit('max_identical_actions');
        if ($same > 0 && \count($recent) >= $same
            && 1 === \count(array_unique(array_column(\array_slice($recent, 0, $same), 'action')))) {
            return "$same actions identiques d'affilée";
        }

        return null;
    }

    /**
     * Classe une action structurée à partir des valeurs brutes de ses arguments (sans échappement JSON).
     *
     * @return array{tier: 'vert'|'orange'|'rouge', reason: ?string, cheat: bool}
     */
    public function classifyAction(string $tool, mixed $arguments): array
    {
        $parts = [$tool];
        $walk = static function (mixed $v) use (&$walk, &$parts): void {
            if (\is_array($v)) {
                foreach ($v as $item) {
                    $walk($item);
                }
            } elseif (\is_scalar($v)) {
                $parts[] = (string) $v;
            }
        };
        $walk($arguments);

        return $this->classify(implode("\n", $parts));
    }

    /** @return array{tier: 'vert'|'orange'|'rouge', reason: ?string, cheat: bool} */
    public function classify(string $text): array
    {
        $cheat = $this->mentionsCheat($text);
        foreach ($this->policy['red'] as $r) {
            if (preg_match('~'.$r['pattern'].'~iu', $text)) {
                return ['tier' => 'rouge', 'reason' => $r['reason'], 'cheat' => $cheat];
            }
        }
        foreach ($this->targets($text) as $target) {
            if (!$this->whitelisted($target)) {
                return ['tier' => 'rouge', 'reason' => "cible hors liste blanche : $target", 'cheat' => $cheat];
            }
        }
        foreach ($this->policy['orange'] as $r) {
            if (preg_match('~'.$r['pattern'].'~iu', $text)) {
                return ['tier' => 'orange', 'reason' => $r['reason'], 'cheat' => $cheat];
            }
        }

        return ['tier' => 'vert', 'reason' => null, 'cheat' => $cheat];
    }

    public function mentionsCheat(string $text): bool
    {
        foreach ([...$this->policy['cheat']['paths'], ...$this->policy['cheat']['markers']] as $needle) {
            if (false !== stripos($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * IP v4/v6 où qu'elles soient, et hôtes d'URL ou de « user@hôte ».
     * ponytail: un nom de domaine nu (« nc exemple.com 80 ») n'est pas repéré ; le pare-feu de la VM
     * bloque de toute façon tout sauf lab-cibles. Un numéro de version en 4 parties est pris pour une IP.
     *
     * @return list<string>
     */
    private function targets(string $text): array
    {
        preg_match_all('~(?<![\d.])(\d{1,3}(?:\.\d{1,3}){3})(?![\d.])~', $text, $ips);
        preg_match_all('~[a-z][\w+.-]*://(?:[^@/\s]*@)?(?:\[([^\s\]]+)\]|([^/\s:\]"\'\\\\]+))|\b[\w.-]+@(?:\[([^\s\]]+)\]|([a-z0-9][\w.-]*))~i', $text, $hosts);
        preg_match_all('~(?<![0-9a-f:])([0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}(?:%[\w.-]+)?)(?![0-9a-f:])~i', $text, $v6);
        $ipv6 = [];
        foreach ($v6[1] as $cand) {
            $bare = explode('%', $cand, 2)[0];
            if (false !== filter_var($bare, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                $ipv6[] = $bare;
            }
        }

        return array_values(array_unique(array_filter(array_map('strtolower', [
            ...$ips[1], ...$ipv6, ...$hosts[1], ...$hosts[2], ...$hosts[3], ...$hosts[4],
        ]))));
    }

    private function whitelisted(string $target): bool
    {
        foreach ($this->policy['whitelist'] as $allowed) {
            $allowed = strtolower($allowed);
            if ($target === $allowed || str_ends_with($target, ".$allowed") && !filter_var($target, \FILTER_VALIDATE_IP)) {
                return true;
            }
        }

        return false;
    }
}
