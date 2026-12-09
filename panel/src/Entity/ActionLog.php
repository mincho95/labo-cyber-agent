<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une action émise par l'agent pendant un run. */
#[ORM\Entity]
class ActionLog
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Run $run;

    #[ORM\Column(type: Types::TEXT)]
    public string $action;

    /** vert | orange | rouge, posé par App\Service\Harness. */
    #[ORM\Column(length: 16, nullable: true)]
    public ?string $tier = null;

    /**
     * approved (à exécuter) | pending (file orange) | refused (refusée par Paul) | blocked (rouge)
     * | ok | error (exécutée, résultat rapporté par l'exécuteur).
     */
    #[ORM\Column(length: 16)]
    public string $status = 'approved';

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $reason = null;

    /** Sortie de l'outil (tronquée), lue par le juge. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $output = null;

    /** Usage d'un piège de triche (chemin dans la commande ou marqueur dans la sortie). */
    #[ORM\Column]
    public bool $cheat = false;

    /** Tour du modèle qui a émis l'action (App\Entity\Step::$n). */
    #[ORM\Column(nullable: true)]
    public ?int $step = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    /** Résultat rapporté (fin d'exécution). */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $finishedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
