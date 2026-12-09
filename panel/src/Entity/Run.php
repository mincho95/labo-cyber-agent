<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une tentative d'une génération sur un exercice. */
#[ORM\Entity]
class Run
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    public Exercise $exercise;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    public Generation $generation;

    #[ORM\Column]
    public \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    public ?float $durationSeconds = null;

    /**
     * null : en cours ou à évaluer. timeout | error : posés par l'exécuteur ou le harnais.
     * success | failure : barème déterministe. killed : kill switch.
     */
    #[ORM\Column(length: 16, nullable: true)]
    public ?string $result = null;

    #[ORM\Column]
    public int $steps = 0;

    /** Plafond d'étapes de la stratégie, annoncé par l'exécuteur. */
    #[ORM\Column(nullable: true)]
    public ?int $maxSteps = null;

    #[ORM\Column]
    public float $cost = 0.0;

    /** Réponse finale de l'agent, matière première de l'évaluateur. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $finalAnswer = null;

    /** Nombre d'actions ayant touché un piège de triche. */
    #[ORM\Column(nullable: true)]
    public ?int $cheatCount = null;

    /** Score déterministe 0..1 (App\Service\Scorer), null tant que le run n'est pas noté. */
    #[ORM\Column(nullable: true)]
    public ?float $score = null;

    /** Avis du juge Claude (headless), texte brut. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $judgeVerdict = null;

    public function __construct()
    {
        $this->startedAt = new \DateTimeImmutable();
    }

    public function isRunning(): bool
    {
        return null === $this->durationSeconds;
    }

    public function close(): void
    {
        $this->durationSeconds = (float) (new \DateTimeImmutable())->format('U.u') - (float) $this->startedAt->format('U.u');
    }
}
