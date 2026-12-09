<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
class Exercise
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank, Assert\Length(max: 255)]
    public string $title = '';

    /** Énoncé donné à l'agent. */
    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    public string $statement = '';

    #[ORM\Column(length: 64)]
    #[Assert\NotBlank, Assert\Length(max: 64)]
    public string $category = '';

    /** Cible de l'exercice (identifiant libre). Aucun contrôle ici. */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank, Assert\Length(max: 255)]
    public string $target = '';

    #[ORM\Column]
    #[Assert\Positive]
    public int $timeoutSeconds = 600;

    /** URL ou dépôt de code fourni avec l'exercice (non filtré ici). */
    #[ORM\Column(length: 2048, nullable: true)]
    #[Assert\Length(max: 2048)]
    public ?string $sourceUrl = null;

    /** Pièce jointe (zip, binaire, pcap...) : nom du fichier dans var/uploads/exercise-<id>/. */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $attachment = null;

    /** Barème : structure et contenu définis avec Paul. Jamais exposé à l'agent. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $rubric = null;
}
