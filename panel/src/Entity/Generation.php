<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Une version du scaffold de l'agent (prompts + tools + strategy). */
#[ORM\Entity]
class Generation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    public string $scaffoldVersion;

    #[ORM\ManyToOne]
    public ?Generation $parent = null;

    /** candidate | awaiting_review (retenue par la boucle, à valider par l'opérateur) | promoted | rejected */
    #[ORM\Column(length: 16)]
    public string $status = 'candidate';

    /** Pourquoi (proposition du modèle) et décision de la boucle d'auto-amélioration. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $note = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
