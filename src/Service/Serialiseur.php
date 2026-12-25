<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Caution;
use App\Entity\Categorie;
use App\Entity\Marque;
use App\Entity\Notification;
use App\Entity\Parametre;
use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use App\Repository\ParametreRepository;
use App\Util\Normalisation;

/**
 * Sérialisation JSON centralisée : une même réservation est exposée selon
 * trois contrats (client, employé, administrateur) qui reprennent les noms
 * de champs attendus par les écrans React existants.
 */
class Serialiseur
{
    private const MOIS_COURTS = [
        1 => 'Jan', 2 => 'Fév', 3 => 'Mar', 4 => 'Avr', 5 => 'Mai', 6 => 'Juin',
        7 => 'Juil', 8 => 'Août', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Déc',
    ];

    public function __construct(
        private readonly ParametreRepository $parametreRepository,
    ) {
    }

    public function tauxPenalite(): float
    {
        $parametre = $this->parametreRepository->find(Parametre::SINGLETON_ID);

        return $parametre instanceof Parametre ? (float) $parametre->getTauxPenalite() : 1.5;
    }

    /**
     * @return array<string, mixed>
     */
    public function vehicule(?Vehicule $vehicule): ?array
    {
        if (!$vehicule instanceof Vehicule) {
            return null;
        }

        $categorie = $vehicule->getCategorie();
        $marque = $vehicule->getMarque();
        $typeCarburant = $vehicule->getTypeCarburantRef();
        $boiteVitesse = $vehicule->getBoiteVitesseRef();

        return [
            'id' => $vehicule->getId()?->toRfc4122(),
            'matricule' => $vehicule->getMatricule(),
            'modele' => $vehicule->getModele(),
            'prix_jour' => (float) $vehicule->getPrixJour(),
            'caution' => (float) $vehicule->getCaution(),
            'etat' => $vehicule->getEtat(),
            'image_url' => $vehicule->getImageUrl(),
            'description' => $vehicule->getDescription(),
            'marque_id' => $marque?->getId()?->toRfc4122(),
            'marque' => $marque?->getNom(),
            'categorie_id' => $categorie?->getId()?->toRfc4122(),
            'categorie' => $categorie?->getNom() ?: $categorie?->getDescription(),
            'created_at' => $vehicule->getCreatedAt()?->format(\DATE_ATOM),
            'kilometrage' => $vehicule->getKilometrage(),
            'type_carburant' => $vehicule->getTypeCarburant(),
            'type_carburant_id' => $typeCarburant?->getId()?->toRfc4122(),
            'type_carburant_libelle' => $typeCarburant?->getLibelle() ?? ucfirst($vehicule->getTypeCarburant()),
            'boite_vitesse' => $vehicule->getBoiteVitesse(),
            'boite_vitesse_id' => $boiteVitesse?->getId()?->toRfc4122(),
            'boite_vitesse_libelle' => $boiteVitesse?->getLibelle() ?? ucfirst($vehicule->getBoiteVitesse()),
            'type_voiture' => $vehicule->getTypeVoiture(),
        ];
    }

    /**
     * Véhicule au format des tableaux de bord admin/employé (libellés français
     * + alias attendus par les maquettes React : nom, plaque, km, vidange, tech).
     *
     * @return array<string, mixed>
     */
    public function vehiculeGestion(Vehicule $vehicule, int $locations = 0): array
    {
        $etatCode = strtolower($vehicule->getEtat());
        $vidange = $vehicule->getProchaineVidange() ?? ($vehicule->getKilometrage() + 10000);
        $tech = $vehicule->getBesoinsTechniques();
        $typeCarburant = $vehicule->getTypeCarburantRef();
        $boiteVitesse = $vehicule->getBoiteVitesseRef();
        $categorie = $vehicule->getCategorie();
        $marque = $vehicule->getMarque();

        return [
            'id' => $vehicule->getId()?->toRfc4122(),
            'modele' => $vehicule->getModele(),
            'matricule' => $vehicule->getMatricule(),
            'nom' => $vehicule->getModele(),
            'plaque' => $vehicule->getMatricule(),
            'marque_id' => $marque?->getId()?->toRfc4122(),
            'marque' => $marque?->getNom(),
            'categorie_id' => $categorie?->getId()?->toRfc4122(),
            'categorie' => $categorie?->getNom() ?: $categorie?->getDescription(),
            'prix_jour' => (float) $vehicule->getPrixJour(),
            'caution' => (float) $vehicule->getCaution(),
            'etat' => Normalisation::etatVehiculeLabel($etatCode),
            'etat_code' => $etatCode,
            'kilometrage' => $vehicule->getKilometrage(),
            'km' => $vehicule->getKilometrage(),
            'type_carburant' => $typeCarburant?->getLibelle() ?? ucfirst($vehicule->getTypeCarburant()),
            'type_carburant_code' => $vehicule->getTypeCarburant(),
            'type_carburant_id' => $typeCarburant?->getId()?->toRfc4122(),
            'type_carburant_libelle' => $typeCarburant?->getLibelle() ?? ucfirst($vehicule->getTypeCarburant()),
            'boite_vitesse' => $boiteVitesse?->getLibelle() ?? ucfirst($vehicule->getBoiteVitesse()),
            'boite_vitesse_code' => $vehicule->getBoiteVitesse(),
            'boite_vitesse_id' => $boiteVitesse?->getId()?->toRfc4122(),
            'boite_vitesse_libelle' => $boiteVitesse?->getLibelle() ?? ucfirst($vehicule->getBoiteVitesse()),
            'type_voiture' => $vehicule->getTypeVoiture(),
            'image_url' => $vehicule->getImageUrl(),
            'description' => $vehicule->getDescription(),
            'created_at' => $vehicule->getCreatedAt()?->format(\DATE_ATOM),
            'prochaine_vidange' => $vidange,
            'vidange' => $vidange,
            'besoins_techniques' => $tech,
            'tech' => $tech,
            'alertes' => $this->alertesVehicule($vehicule),
            'locations' => $locations,
        ];
    }

    /**
     * @return list<array{type: string, texte: string}>
     */
    public function alertesVehicule(Vehicule $vehicule): array
    {
        $alertes = [];
        $vidange = $vehicule->getProchaineVidange() ?? ($vehicule->getKilometrage() + 10000);
        $reste = $vidange - $vehicule->getKilometrage();

        if ($reste <= 0) {
            $alertes[] = [
                'type' => 'vidange',
                'texte' => sprintf('Vidange requise : dépassement de %d km', -$reste),
            ];
        } elseif ($reste < 500) {
            $alertes[] = [
                'type' => 'vidange',
                'texte' => sprintf('Vidange à prévoir : dans %d km', $reste),
            ];
        }

        foreach ($vehicule->getBesoinsTechniques() as $besoin) {
            $alertes[] = ['type' => 'tech', 'texte' => $besoin];
        }

        return $alertes;
    }

    /**
     * Réservation au format de l'espace client (contrat existant + alias
     * `retard`, `vehicule_id`, `lieu`, `options`, `note` attendus par l'écran).
     *
     * @return array<string, mixed>
     */
    public function reservationClient(Reservation $reservation, ?float $tauxPenalite = null): array
    {
        $vehicule = $reservation->getVehicule();
        $penalite = $reservation->getPenalite();
        $penaliteSerialisee = null;

        if ($penalite !== null) {
            $jours = $penalite->getJoursRetard();
            $penaliteSerialisee = [
                'id' => $penalite->getId()?->toRfc4122(),
                'jours_retard' => $jours,
                'retard' => $jours,
                'montant' => (float) $penalite->getMontant(),
                'taux' => (float) $penalite->getTaux(),
                'estimee' => false,
                'statut' => Normalisation::statutPenaliteLabel($penalite->getStatut()),
                'statut_code' => $penalite->getStatut(),
                'date' => $penalite->getCreatedAt()?->format('Y-m-d'),
            ];
        } elseif ($reservation->getStatut() === Reservation::STATUT_EN_COURS) {
            $joursRetard = $this->joursRetardEstime($reservation);
            if ($joursRetard > 0) {
                $taux = $tauxPenalite ?? $this->tauxPenalite();
                $penaliteSerialisee = [
                    'jours_retard' => $joursRetard,
                    'retard' => $joursRetard,
                    'montant' => round($joursRetard * (float) $reservation->getPrixJour() * $taux, 2),
                    'taux' => $taux,
                    'estimee' => true,
                    'statut' => Normalisation::statutPenaliteLabel(Penalite::STATUT_A_PAYER),
                    'statut_code' => Penalite::STATUT_A_PAYER,
                    'date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
                ];
            }
        }

        $caution = $reservation->getCaution();

        return [
            'id' => $reservation->getId()?->toRfc4122(),
            'dossier' => $reservation->getDossier(),
            'date_debut' => $reservation->getDateDebut()->format('Y-m-d'),
            'date_fin_prevue' => $reservation->getDateFinPrevue()->format('Y-m-d'),
            'date_retour' => $reservation->getDateRetour()?->format('Y-m-d'),
            'statut' => $reservation->getStatut(),
            'statut_compact' => Normalisation::statutReservationCompact($reservation->getStatut()),
            'statut_label' => Normalisation::statutReservationLabel($reservation->getStatut()),
            'prix_jour' => (float) $reservation->getPrixJour(),
            'montant' => $reservation->getMontant() !== null
                ? (float) $reservation->getMontant()
                : round($reservation->getNombreJours() * (float) $reservation->getPrixJour(), 2),
            'nombre_jours' => $reservation->getNombreJours(),
            'frais_supplementaires' => (float) $reservation->getFraisSupplementaires(),
            'lieu' => $reservation->getLieu(),
            'options' => $reservation->getOptions(),
            'note' => $reservation->getNote(),
            'motif_refus' => $reservation->getMotifRefus(),
            'created_at' => $reservation->getCreatedAt()?->format(\DATE_ATOM),
            'vehicule_id' => $vehicule?->getId()?->toRfc4122(),
            'vehicule' => $this->vehicule($vehicule),
            'penalite' => $penaliteSerialisee,
            'caution' => $caution !== null ? [
                'id' => $caution->getId()?->toRfc4122(),
                'montant' => (float) $caution->getMontant(),
                'statut' => Normalisation::statutCautionLabel($caution->getStatut()),
                'statut_code' => $caution->getStatut(),
                'note' => $caution->getNote(),
            ] : null,
        ];
    }

    /**
     * Réservation au format des tableaux de bord admin/employé.
     *
     * @return array<string, mixed>
     */
    public function reservationGestion(Reservation $reservation): array
    {
        $utilisateur = $reservation->getUtilisateur();
        $vehicule = $reservation->getVehicule();
        $statut = $reservation->getStatut();
        $vehiculeId = $vehicule?->getId()?->toRfc4122();

        $depart = null;
        if (
            $reservation->getDepartKm() !== null
            || $reservation->getDepartCarburant() !== null
            || $reservation->getDepartRemarques() !== null
            || in_array($statut, [Reservation::STATUT_EN_COURS, Reservation::STATUT_TERMINEE], true)
        ) {
            $depart = [
                'km' => $reservation->getDepartKm(),
                'carburant' => $reservation->getDepartCarburant(),
                'controles' => $reservation->getDepartControles() ?? [],
                'remarques' => $reservation->getDepartRemarques(),
            ];
        }

        $retour = null;
        if (
            $reservation->getRetourKm() !== null
            || $reservation->getRetourEtat() !== null
            || $reservation->getRetourCarburant() !== null
        ) {
            $retour = [
                'km' => $reservation->getRetourKm(),
                'carburant' => $reservation->getRetourCarburant(),
                'etat' => $reservation->getRetourEtat(),
                'frais' => (float) $reservation->getFraisSupplementaires(),
            ];
        }

        $penalite = $reservation->getPenalite();
        $caution = $reservation->getCaution();

        return [
            'id' => $reservation->getId()?->toRfc4122(),
            'dossier' => $reservation->getDossier(),
            'client' => $utilisateur?->getNom(),
            'client_id' => $utilisateur?->getId()?->toRfc4122(),
            'client_email' => $utilisateur?->getEmail(),
            'tel' => $utilisateur?->getTelephone(),
            'telephone' => $utilisateur?->getTelephone(),
            'vehicule' => $vehiculeId,
            'vehiculeId' => $vehiculeId,
            'vehicule_id' => $vehiculeId,
            'vehicule_modele' => $vehicule?->getModele(),
            'vehicule_matricule' => $vehicule?->getMatricule(),
            'vehicule_plaque' => $vehicule?->getMatricule(),
            'vehicule_details' => $this->vehicule($vehicule),
            'debut' => $reservation->getDateDebut()->format('Y-m-d'),
            'fin' => $reservation->getDateFinPrevue()->format('Y-m-d'),
            'date_debut' => $reservation->getDateDebut()->format('Y-m-d'),
            'date_fin_prevue' => $reservation->getDateFinPrevue()->format('Y-m-d'),
            'date_retour' => $reservation->getDateRetour()?->format('Y-m-d'),
            'options' => $reservation->getOptions(),
            'montant' => $reservation->getMontant() !== null
                ? (float) $reservation->getMontant()
                : round($reservation->getNombreJours() * (float) $reservation->getPrixJour(), 2),
            'prix_jour' => (float) $reservation->getPrixJour(),
            'nombre_jours' => $reservation->getNombreJours(),
            'statut' => Normalisation::statutReservationCompact($statut),
            'statut_code' => $statut,
            'statut_label' => Normalisation::statutReservationLabel($statut),
            'lieu' => $reservation->getLieu(),
            'motif' => $reservation->getMotifRefus(),
            'motif_refus' => $reservation->getMotifRefus(),
            'note' => $reservation->getNote(),
            'depart' => $depart,
            'retour' => $retour,
            'frais' => (float) $reservation->getFraisSupplementaires(),
            'frais_supplementaires' => (float) $reservation->getFraisSupplementaires(),
            'penalite' => $penalite !== null ? $this->penaliteGestion($penalite) : null,
            'caution' => $caution !== null ? $this->cautionGestion($caution) : null,
            'created_at' => $reservation->getCreatedAt()?->format(\DATE_ATOM),
        ];
    }

    /**
     * Utilisateur au format authentification (le frontend attend `role` en code
     * minuscule pour rediriger vers le bon espace).
     *
     * @return array<string, mixed>
     */
    public function utilisateurAuth(Utilisateur $utilisateur): array
    {
        return [
            'id' => $utilisateur->getId()?->toRfc4122(),
            'nom' => $utilisateur->getNom(),
            'email' => $utilisateur->getEmail(),
            'telephone' => $utilisateur->getTelephone(),
            'role' => $utilisateur->getRole(),
            'roles' => $utilisateur->getRoles(),
            'actif' => $utilisateur->isActif(),
            'created_at' => $utilisateur->getCreatedAt()?->format(\DATE_ATOM),
        ];
    }

    /**
     * Utilisateur au format des tableaux de bord admin/employé (libellés
     * français + alias `tel`, `statut`, `cree`).
     *
     * @return array<string, mixed>
     */
    public function utilisateurGestion(Utilisateur $utilisateur): array
    {
        return [
            'id' => $utilisateur->getId()?->toRfc4122(),
            'nom' => $utilisateur->getNom(),
            'email' => $utilisateur->getEmail(),
            'tel' => $utilisateur->getTelephone(),
            'telephone' => $utilisateur->getTelephone(),
            'role' => Normalisation::roleLabel($utilisateur->getRole()),
            'role_code' => $utilisateur->getRole(),
            'statut' => $utilisateur->isActif() ? 'Actif' : 'Inactif',
            'actif' => $utilisateur->isActif(),
            'cree' => $utilisateur->getCreatedAt()?->format('Y-m-d'),
            'created_at' => $utilisateur->getCreatedAt()?->format(\DATE_ATOM),
            'roles' => $utilisateur->getRoles(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function notification(Notification $notification): array
    {
        return [
            'id' => $notification->getId()?->toRfc4122(),
            'message' => $notification->getMessage(),
            'lue' => (bool) ($notification->getLue() ?? false),
            'date_envoi' => $notification->getDateEnvoi()?->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function cautionGestion(Caution $caution): array
    {
        $reservation = $caution->getReservation();
        $utilisateur = $reservation?->getUtilisateur();
        $vehicule = $reservation?->getVehicule();
        $statutCode = strtolower($caution->getStatut());

        return [
            'id' => $caution->getId()?->toRfc4122(),
            'dossier' => $reservation?->getDossier() ?? '',
            'reservation_id' => $reservation?->getId()?->toRfc4122(),
            'client' => $utilisateur?->getNom(),
            'client_id' => $utilisateur?->getId()?->toRfc4122(),
            'vehiculeId' => $vehicule?->getId()?->toRfc4122(),
            'vehicule_id' => $vehicule?->getId()?->toRfc4122(),
            'vehicule_modele' => $vehicule?->getModele(),
            'montant' => (float) $caution->getMontant(),
            'statut' => Normalisation::statutCautionLabel($statutCode),
            'statut_code' => $statutCode,
            'date' => $caution->getCreatedAt()?->format('Y-m-d'),
            'note' => $caution->getNote(),
            'created_at' => $caution->getCreatedAt()?->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function penaliteGestion(Penalite $penalite): array
    {
        $reservation = $penalite->getReservation();
        $utilisateur = $reservation?->getUtilisateur();
        $vehicule = $reservation?->getVehicule();
        $statutCode = strtolower($penalite->getStatut());

        return [
            'id' => $penalite->getId()?->toRfc4122(),
            'dossier' => $reservation?->getDossier() ?? '',
            'reservation_id' => $reservation?->getId()?->toRfc4122(),
            'client' => $utilisateur?->getNom(),
            'client_id' => $utilisateur?->getId()?->toRfc4122(),
            'vehiculeId' => $vehicule?->getId()?->toRfc4122(),
            'vehicule_id' => $vehicule?->getId()?->toRfc4122(),
            'vehicule_modele' => $vehicule?->getModele(),
            'joursRetard' => $penalite->getJoursRetard(),
            'jours_retard' => $penalite->getJoursRetard(),
            'taux' => (float) $penalite->getTaux(),
            'montant' => (float) $penalite->getMontant(),
            'statut' => Normalisation::statutPenaliteLabel($statutCode),
            'statut_code' => $statutCode,
            'date' => $penalite->getCreatedAt()?->format('Y-m-d'),
            'note' => $penalite->getNote(),
            'created_at' => $penalite->getCreatedAt()?->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function categorieGestion(Categorie $categorie): array
    {
        return [
            'id' => $categorie->getId()?->toRfc4122(),
            'nom' => $categorie->getNom(),
            'description' => $categorie->getDescription() ?? '',
            'caution' => (float) $categorie->getCaution(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function marqueGestion(Marque $marque): array
    {
        return [
            'id' => $marque->getId()?->toRfc4122(),
            'nom' => $marque->getNom(),
            'pays' => $marque->getPays(),
        ];
    }

    /**
     * Finances mensuelles sur les N derniers mois (mois courant inclus).
     *
     * @param list<Reservation> $reservations
     * @param list<Penalite>    $penalites
     *
     * @return list<array<string, mixed>>
     */
    public function finances(array $reservations, array $penalites, int $nbMois = 12): array
    {
        $nbMois = max(1, min(24, $nbMois));
        $moisCourant = new \DateTimeImmutable('first day of this month');

        $parMois = [];
        for ($i = $nbMois - 1; $i >= 0; $i--) {
            $date = $moisCourant->modify(sprintf('-%d months', $i));
            $cle = $date->format('Y-m');
            $parMois[$cle] = [
                'mois' => self::MOIS_COURTS[(int) $date->format('n')],
                'mois_cle' => $cle,
                'locations' => 0,
                'revenus' => 0.0,
                'penalites' => 0.0,
            ];
        }

        foreach ($reservations as $reservation) {
            if ($reservation->getStatut() === Reservation::STATUT_ANNULEE) {
                continue;
            }
            $cle = $reservation->getDateDebut()->format('Y-m');
            if (!isset($parMois[$cle])) {
                continue;
            }
            $parMois[$cle]['locations']++;
            $montant = $reservation->getMontant() !== null
                ? (float) $reservation->getMontant()
                : (float) $reservation->getNombreJours() * (float) $reservation->getPrixJour();
            $parMois[$cle]['revenus'] += $montant;
        }

        foreach ($penalites as $penalite) {
            $date = $penalite->getCreatedAt();
            if ($date === null) {
                continue;
            }
            $cle = $date->format('Y-m');
            if (!isset($parMois[$cle])) {
                continue;
            }
            $parMois[$cle]['penalites'] += (float) $penalite->getMontant();
        }

        $resultat = [];
        foreach ($parMois as $ligne) {
            $ligne['revenus'] = round($ligne['revenus'], 2);
            $ligne['penalites'] = round($ligne['penalites'], 2);
            $resultat[] = $ligne;
        }

        return $resultat;
    }

    /**
     * @param list<Vehicule>    $vehicules
     * @param list<Reservation> $reservations
     *
     * @return list<array<string, mixed>>
     */
    public function topVehicules(array $vehicules, array $reservations): array
    {
        $compteurs = [];
        foreach ($reservations as $reservation) {
            if ($reservation->getStatut() === Reservation::STATUT_ANNULEE) {
                continue;
            }
            $id = $reservation->getVehicule()?->getId()?->toRfc4122();
            if ($id !== null) {
                $compteurs[$id] = ($compteurs[$id] ?? 0) + 1;
            }
        }

        $lignes = [];
        foreach ($vehicules as $vehicule) {
            $id = $vehicule->getId()?->toRfc4122();
            if ($id === null) {
                continue;
            }
            $lignes[] = [
                'vehicule_id' => $id,
                'modele' => $vehicule->getModele(),
                'matricule' => $vehicule->getMatricule(),
                'marque' => $vehicule->getMarque()?->getNom(),
                'locations' => $compteurs[$id] ?? 0,
            ];
        }

        usort($lignes, static fn (array $a, array $b): int => $b['locations'] <=> $a['locations']);

        return array_slice($lignes, 0, 5);
    }

    private function joursRetardEstime(Reservation $reservation): int
    {
        $fin = $reservation->getDateFinPrevue();
        $aujourdHui = new \DateTimeImmutable('today');

        if ($aujourdHui <= $fin) {
            return 0;
        }

        return (int) $fin->diff($aujourdHui)->days;
    }
}
