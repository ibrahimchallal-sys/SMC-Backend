<?php

namespace App\Entity;

use App\Repository\ParametreRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ParametreRepository::class)]
#[ORM\Table(name: 'parametres')]
class Parametre
{
    public const SINGLETON_ID = 1;

    #[ORM\Id]
    #[ORM\Column(name: 'id', type: 'smallint', options: ['default' => self::SINGLETON_ID])]
    private ?int $id = self::SINGLETON_ID;

    #[ORM\Column(name: 'taux_penalite', type: 'decimal', precision: 5, scale: 2, options: ['default' => '1.50'])]
    private string $tauxPenalite = '1.50';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getTauxPenalite(): string
    {
        return $this->tauxPenalite;
    }

    public function setTauxPenalite(string $tauxPenalite): static
    {
        $this->tauxPenalite = $tauxPenalite;

        return $this;
    }
}
