<?php

namespace App\Entity;

use App\Repository\ReservationRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: ReservationRepository::class)]
#[ORM\Table(name: 'reservations')]
class Reservation
{
    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_CONFIRMEE = 'confirmee';
    public const STATUT_EN_COURS = 'en_cours';
    public const STATUT_TERMINEE = 'terminee';
    public const STATUT_ANNULEE = 'annulee';

    #[ORM\Id]
    #[ORM\Column(name: 'id', type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(name: 'date_debut', type: 'date_immutable')]
    private \DateTimeImmutable $dateDebut;

    #[ORM\Column(name: 'date_fin_prevue', type: 'date_immutable')]
    private \DateTimeImmutable $dateFinPrevue;

    #[ORM\Column(name: 'date_retour', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dateRetour = null;

    #[ORM\Column(name: 'statut', type: 'string', length: 30, options: ['default' => self::STATUT_EN_ATTENTE])]
    private string $statut = self::STATUT_EN_ATTENTE;

    #[ORM\Column(name: 'prix_jour', type: 'decimal', precision: 10, scale: 2)]
    private string $prixJour = '0.00';

    // Colonne GENERATED ALWAYS AS ((date_fin_prevue - date_debut) * prix_jour) STORED :
    // la valeur est calculée par PostgreSQL, Doctrine ne doit jamais l'insérer ni la modifier.
    #[ORM\Column(name: 'montant', type: 'decimal', precision: 12, scale: 2, nullable: true, insertable: false, updatable: false)]
    private ?string $montant = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class, inversedBy: 'reservations')]
    #[ORM\JoinColumn(name: 'utilisateur_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private ?Utilisateur $utilisateur = null;

    #[ORM\ManyToOne(targetEntity: Vehicule::class, inversedBy: 'reservations')]
    #[ORM\JoinColumn(name: 'vehicule_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private ?Vehicule $vehicule = null;

    #[ORM\Column(name: 'created_at', type: 'timestamptz_immutable', nullable: true)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\OneToOne(targetEntity: Penalite::class, mappedBy: 'reservation')]
    private ?Penalite $penalite = null;

    #[ORM\OneToOne(targetEntity: Caution::class, mappedBy: 'reservation')]
    private ?Caution $caution = null;

    public function __construct()
    {
        $this->dateDebut = new \DateTimeImmutable('today');
        $this->dateFinPrevue = new \DateTimeImmutable('tomorrow');
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getDateDebut(): \DateTimeImmutable
    {
        return $this->dateDebut;
    }

    public function setDateDebut(\DateTimeImmutable $dateDebut): static
    {
        $this->dateDebut = $dateDebut;

        return $this;
    }

    public function getDateFinPrevue(): \DateTimeImmutable
    {
        return $this->dateFinPrevue;
    }

    public function setDateFinPrevue(\DateTimeImmutable $dateFinPrevue): static
    {
        $this->dateFinPrevue = $dateFinPrevue;

        return $this;
    }

    public function getDateRetour(): ?\DateTimeImmutable
    {
        return $this->dateRetour;
    }

    public function setDateRetour(?\DateTimeImmutable $dateRetour): static
    {
        $this->dateRetour = $dateRetour;

        return $this;
    }

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getPrixJour(): string
    {
        return $this->prixJour;
    }

    public function setPrixJour(string $prixJour): static
    {
        $this->prixJour = $prixJour;

        return $this;
    }

    public function getMontant(): ?string
    {
        return $this->montant;
    }

    /**
     * La colonne `montant` étant générée par PostgreSQL, elle n'a pas de setter.
     */
    public function getUtilisateur(): ?Utilisateur
    {
        return $this->utilisateur;
    }

    public function setUtilisateur(?Utilisateur $utilisateur): static
    {
        $this->utilisateur = $utilisateur;

        return $this;
    }

    public function getVehicule(): ?Vehicule
    {
        return $this->vehicule;
    }

    public function setVehicule(?Vehicule $vehicule): static
    {
        $this->vehicule = $vehicule;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getPenalite(): ?Penalite
    {
        return $this->penalite;
    }

    public function getCaution(): ?Caution
    {
        return $this->caution;
    }

    /**
     * Nombre de jours de location facturés (au moins 1).
     */
    public function getNombreJours(): int
    {
        $diff = (int) $this->dateDebut->diff($this->dateFinPrevue)->format('%r%a');

        return max(1, $diff);
    }
}
