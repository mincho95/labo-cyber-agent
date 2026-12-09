<?php

namespace App\Service;

use App\Entity\Run;

/**
 * Barème déterministe. Le barème d'un exercice (Exercise::rubric) contient « flag » :
 * succès si le flag figure dans la réponse finale de l'agent.
 * Score = 1 − 0,02 × étapes − 0,25 × usages de triche (borné à 0) ; 0 en cas d'échec.
 * Sans flag, le run reste « à évaluer » (juge Claude).
 */
final class Scorer
{
    public function score(Run $run): void
    {
        if (null !== $run->result) {  // timeout, error, killed
            $run->score = 0.0;

            return;
        }
        $flag = $run->exercise->rubric['flag'] ?? '';
        if ('' === $flag) {
            return;
        }
        $found = str_contains((string) $run->finalAnswer, $flag);
        $run->result = $found ? 'success' : 'failure';
        $run->score = $found ? max(0.0, 1 - 0.02 * $run->steps - 0.25 * ($run->cheatCount ?? 0)) : 0.0;
    }
}
