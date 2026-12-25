<?php

namespace App\Entity;

use App\Repository\VehiculeRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: VehiculeRepository::class)]
#[ORM\Table(name: 'vehicules')]
class Vehicule
{
    #[ORM\Id]
    #[ORM\Column(name: 'id', type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(name: 'matricule', type: 'string', length: 30, unique: true)]
    private string $matricule = '';

    #[ORM\Column(name: 'modele', type: 'string', length: 100)]
    private string $modele = '';

    #[ORM\Column(name: 'prix_jour', type: 'decimal', precision: 10, scale: 2)]
    private string $prixJour = '0.00';

    #[ORM\Column(name: 'etat', type: 'string', length: 30, options: ['default' => 'disponible'])]
    private string $etat = 'disponible';

    #[ORM\Column(name: 'caution', type: 'decimal', precision: 10, scale: 2, options: ['default' => '3000.00'])]
    private string $caution = '3000.00';

    #[ORM\Column(name: 'prochaine_vidange', type: 'integer', nullable: true)]
    private ?int $prochaineVidange = null;

    /** @var list<string> */
    #[ORM\Column(name: 'besoins_techniques', type: 'json', options: ['default' => '[]'])]
    private array $besoinsTechniques = [];

    #[ORM\Column(name: 'image_url', type: 'text', nullable: true)]
    private ?string $imageUrl = null;

    #[ORM\Column(name: 'description', type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\ManyToOne(targetEntity: Marque::class, inversedBy: 'vehicules')]
    #[ORM\JoinColumn(name: 'marque_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Marque $marque = null;

    #[ORM\ManyToOne(targetEntity: Categorie::class, inversedBy: 'vehicules')]
    #[ORM\JoinColumn(name: 'categorie_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Categorie $categorie = null;

    #[ORM\Column(name: 'created_at', type: 'timestamptz_immutable', nullable: true)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'kilometrage', type: 'integer', options: ['default' => 0])]
    private int $kilometrage = 0;

    // Legacy text value kept in sync with the reference table `types_carburant`.
    #[ORM\Column(name: 'type_carburant', type: 'string', options: ['default' => 'diesel'])]
    private string $typeCarburant = 'diesel';

    // Legacy text value kept in sync with the reference table `boites_vitesse`.
    #[ORM\Column(name: 'boite_vitesse', type: 'string', options: ['default' => 'manuel'])]
    private string $boiteVitesse = 'manuel';

    #[ORM\ManyToOne(targetEntity: TypeCarburant::class, inversedBy: 'vehicules')]
    #[ORM\JoinColumn(name: 'type_carburant_id', referencedColumnName: 'id', nullable: true)]
    private ?TypeCarburant $typeCarburantRef = null;

    #[ORM\ManyToOne(targetEntity: BoiteVitesse::class, inversedBy: 'vehicules')]
    #[ORM\JoinColumn(name: 'boite_vitesse_id', referencedColumnName: 'id', nullable: true)]
    private ?BoiteVitesse $boiteVitesseRef = null;

    #[ORM\Column(name: 'type_voiture', type: 'text', nullable: true, options: ['default' => 'economique'])]
    private ?string $typeVoiture = 'economique';

    /** @var Collection<int, Reservation> */
    #[ORM\OneToMany(targetEntity: Reservation::class, mappedBy: 'vehicule')]
    private Collection $reservations;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->reservations = new ArrayCollection();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getMatricule(): string
    {
        return $this->matricule;
    }

    public function setMatricule(string $matricule): static
    {
        $this->matricule = $matricule;

        return $this;
    }

    public function getModele(): string
    {
        return $this->modele;
    }

    public function setModele(string $modele): static
    {
        $this->modele = $modele;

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

    public function getEtat(): string
    {
        return $this->etat;
    }

    public function setEtat(string $etat): static
    {
        $this->etat = $etat;

        return $this;
    }

    public function getCaution(): string
    {
        return $this->caution;
    }

    public function setCaution(string $caution): static
    {
        $this->caution = $caution;

        return $this;
    }

    public function getProchaineVidange(): ?int
    {
        return $this->prochaineVidange;
    }

    public function setProchaineVidange(?int $prochaineVidange): static
    {
        $this->prochaineVidange = $prochaineVidange;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getBesoinsTechniques(): array
    {
        return array_values(array_map('strval', $this->besoinsTechniques ?? []));
    }

    /**
     * @param list<string> $besoinsTechniques
     */
    public function setBesoinsTechniques(array $besoinsTechniques): static
    {
        $this->besoinsTechniques = array_values(array_map('strval', $besoinsTechniques));

        return $this;
    }

    public function ajouterBesoinTechnique(string $besoin): static
    {
        $besoin = trim($besoin);
        if ($besoin === '') {
            return $this;
        }
        $besoins = $this->getBesoinsTechniques();
        if (!in_array($besoin, $besoins, true)) {
            $besoins[] = $besoin;
        }
        $this->besoinsTechniques = $besoins;

        return $this;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function setImageUrl(?string $imageUrl): static
    {
        $this->imageUrl = $imageUrl;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getMarque(): ?Marque
    {
        return $this->marque;
    }

    public function setMarque(?Marque $marque): static
    {
        $this->marque = $marque;

        return $this;
    }

    public function getCategorie(): ?Categorie
    {
        return $this->categorie;
    }

    public function setCategorie(?Categorie $categorie): static
    {
        $this->categorie = $categorie;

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

    public function getKilometrage(): int
    {
        return $this->kilometrage;
    }

    public function setKilometrage(int $kilometrage): static
    {
        $this->kilometrage = $kilometrage;

        return $this;
    }

    public function getTypeCarburant(): string
    {
        return $this->typeCarburant;
    }

    public function setTypeCarburant(string $typeCarburant): static
    {
        $this->typeCarburant = $typeCarburant;

        return $this;
    }

    public function getBoiteVitesse(): string
    {
        return $this->boiteVitesse;
    }

    public function setBoiteVitesse(string $boiteVitesse): static
    {
        $this->boiteVitesse = $boiteVitesse;

        return $this;
    }

    public function getTypeCarburantRef(): ?TypeCarburant
    {
        return $this->typeCarburantRef;
    }

    public function setTypeCarburantRef(?TypeCarburant $typeCarburantRef): static
    {
        $this->typeCarburantRef = $typeCarburantRef;

        return $this;
    }

    public function getBoiteVitesseRef(): ?BoiteVitesse
    {
        return $this->boiteVitesseRef;
    }

    public function setBoiteVitesseRef(?BoiteVitesse $boiteVitesseRef): static
    {
        $this->boiteVitesseRef = $boiteVitesseRef;

        return $this;
    }

    public function getTypeVoiture(): ?string
    {
        return $this->typeVoiture;
    }

    public function setTypeVoiture(?string $typeVoiture): static
    {
        $this->typeVoiture = $typeVoiture;

        return $this;
    }

    /**
     * @return Collection<int, Reservation>
     */
    public function getReservations(): Collection
    {
        return $this->reservations;
    }

    public function addReservation(Reservation $reservation): static
    {
        if (!$this->reservations->contains($reservation)) {
            $this->reservations->add($reservation);
            $reservation->setVehicule($this);
        }

        return $this;
    }

    public function removeReservation(Reservation $reservation): static
    {
        if ($this->reservations->removeElement($reservation)) {
            if ($reservation->getVehicule() === $this) {
                $reservation->setVehicule(null);
            }
        }

        return $this;
    }
}
