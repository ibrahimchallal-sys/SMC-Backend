<?php

namespace App\Entity;

use App\Repository\PenaliteRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: PenaliteRepository::class)]
#[ORM\Table(name: 'penalites')]
class Penalite
{
    public const STATUT_A_PAYER = 'a_payer';
    public const STATUT_PAYEE = 'payee';

    #[ORM\Id]
    #[ORM\Column(name: 'id', type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(name: 'jours_retard', type: 'integer')]
    private int $joursRetard = 0;

    #[ORM\Column(name: 'montant', type: 'decimal', precision: 12, scale: 2)]
    private string $montant = '0.00';

    #[ORM\Column(name: 'taux', type: 'decimal', precision: 5, scale: 2, options: ['default' => '1.50'])]
    private string $taux = '1.50';

    #[ORM\Column(name: 'statut', type: 'string', length: 20, options: ['default' => self::STATUT_A_PAYER])]
    private string $statut = self::STATUT_A_PAYER;

    #[ORM\Column(name: 'note', type: 'text', nullable: true)]
    private ?string $note = null;

    #[ORM\OneToOne(targetEntity: Reservation::class, inversedBy: 'penalite')]
    #[ORM\JoinColumn(name: 'reservation_id', referencedColumnName: 'id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private ?Reservation $reservation = null;

    #[ORM\Column(name: 'created_at', type: 'timestamptz_immutable', nullable: true)]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getJoursRetard(): int
    {
        return $this->joursRetard;
    }

    public function setJoursRetard(int $joursRetard): static
    {
        $this->joursRetard = $joursRetard;

        return $this;
    }

    public function getMontant(): string
    {
        return $this->montant;
    }

    public function setMontant(string $montant): static
    {
        $this->montant = $montant;

        return $this;
    }

    public function getTaux(): string
    {
        return $this->taux;
    }

    public function setTaux(string $taux): static
    {
        $this->taux = $taux;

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

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getReservation(): ?Reservation
    {
        return $this->reservation;
    }

    public function setReservation(?Reservation $reservation): static
    {
        $this->reservation = $reservation;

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
}
