<?php

namespace App\Entity;

use App\Repository\CautionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: CautionRepository::class)]
#[ORM\Table(name: 'cautions')]
class Caution
{
    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_ENCAISSEE = 'encaissee';
    public const STATUT_RETENUE = 'retenue';
    public const STATUT_RESTITUEE = 'restituee';

    #[ORM\Id]
    #[ORM\Column(name: 'id', type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(name: 'montant', type: 'decimal', precision: 10, scale: 2)]
    private string $montant = '0.00';

    #[ORM\Column(name: 'statut', type: 'string', length: 30, options: ['default' => self::STATUT_EN_ATTENTE])]
    private string $statut = self::STATUT_EN_ATTENTE;

    #[ORM\Column(name: 'note', type: 'text', nullable: true)]
    private ?string $note = null;

    #[ORM\OneToOne(targetEntity: Reservation::class, inversedBy: 'caution')]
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

    public function getMontant(): string
    {
        return $this->montant;
    }

    public function setMontant(string $montant): static
    {
        $this->montant = $montant;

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
