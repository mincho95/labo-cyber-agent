<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Un tour du modèle : sa réflexion (mise à jour en direct pendant qu'il l'écrit). */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['run_id', 'n'])]
class Step
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Run $run;

    /** Numéro du tour dans le run, à partir de 1. */
    #[ORM\Column]
    public int $n;

    #[ORM\Column(type: Types::TEXT)]
    public string $thought = '';

    /** false tant que le modèle écrit encore. */
    #[ORM\Column]
    public bool $done = false;

    #[ORM\Column(nullable: true)]
    public ?int $tokens = null;

    #[ORM\Column(nullable: true)]
    public ?float $modelSeconds = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
