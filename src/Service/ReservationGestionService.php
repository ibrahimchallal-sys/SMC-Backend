<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Caution;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Exception\ReservationException;
use App\Util\Normalisation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Transitions métier d'une réservation côté employé / administrateur :
 * confirmation, refus, départ (check-out), retour (check-in), changement de statut.
 */
class ReservationGestionService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NotificationService $notifications,
        private readonly PenaliteService $penalites,
    ) {
    }

    public function cautionParDefaut(Vehicule $vehicule): string
    {
        $montant = (float) $vehicule->getCaution();
        if ($montant <= 0) {
            $montant = (float) ($vehicule->getCategorie()?->getCaution() ?? 3000);
        }
        if ($montant <= 0) {
            $montant = 3000;
        }

        return number_format($montant, 2, '.', '');
    }

    public function creerCaution(Reservation $reservation, string $statut = Caution::STATUT_EN_ATTENTE): Caution
    {
        $vehicule = $reservation->getVehicule();
        $montant = $vehicule instanceof Vehicule ? $this->cautionParDefaut($vehicule) : '3000.00';

        $caution = (new Caution())
            ->setReservation($reservation)
            ->setMontant($montant)
            ->setStatut($statut)
            ->setCreatedAt(new \DateTimeImmutable());

        $this->entityManager->persist($caution);
        $reservation->setCaution($caution);

        return $caution;
    }

    public function confirmer(Reservation $reservation): void
    {
        if ($reservation->getStatut() !== Reservation::STATUT_EN_ATTENTE) {
            throw new ReservationException('Seule une réservation en attente peut être confirmée.', 409);
        }

        $reservation->setStatut(Reservation::STATUT_CONFIRMEE);
        $this->notifierClient($reservation, sprintf('Votre réservation %s a été confirmée.', $reservation->getDossier()));
        $this->entityManager->flush();
    }

    public function refuser(Reservation $reservation, string $motif): void
    {
        if ($reservation->getStatut() !== Reservation::STATUT_EN_ATTENTE) {
            throw new ReservationException('Seule une réservation en attente peut être refusée.', 409);
        }

        $motif = trim($motif);
        if ($motif === '') {
            throw new ReservationException('Le motif du refus est obligatoire.', 422);
        }

        $reservation->setStatut(Reservation::STATUT_ANNULEE)->setMotifRefus($motif);
        $this->notifierClient(
            $reservation,
            sprintf('Votre réservation %s a été refusée : %s.', $reservation->getDossier(), $motif),
        );
        $this->entityManager->flush();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function enregistrerDepart(Reservation $reservation, array $data, ?\DateTimeImmutable $today = null): void
    {
        if ($reservation->getStatut() !== Reservation::STATUT_CONFIRMEE) {
            throw new ReservationException('Le départ ne peut être enregistré que pour une réservation confirmée.', 409);
        }

        $vehicule = $reservation->getVehicule();
        if (!$vehicule instanceof Vehicule) {
            throw new ReservationException('Véhicule introuvable.', 404);
        }

        if (!array_key_exists('km', $data) || !is_numeric($data['km'])) {
            throw new ReservationException('Le kilométrage de départ est obligatoire.', 422);
        }
        $km = (int) $data['km'];
        if ($km < 0) {
            throw new ReservationException('Le kilométrage de départ doit être positif.', 422);
        }
        if ($km < $vehicule->getKilometrage()) {
            throw new ReservationException(
                'Le kilométrage de départ ne peut pas être inférieur au kilométrage actuel du véhicule.',
                422,
            );
        }

        $carburant = isset($data['carburant']) ? trim((string) $data['carburant']) : '';
        $remarques = isset($data['remarques']) ? trim((string) $data['remarques']) : '';

        $reservation
            ->setStatut(Reservation::STATUT_EN_COURS)
            ->setDepartKm($km)
            ->setDepartCarburant($carburant !== '' ? mb_substr($carburant, 0, 20) : null)
            ->setDepartControles(array_key_exists('controles', $data) ? Normalisation::listeTextes($data['controles']) : null)
            ->setDepartRemarques($remarques !== '' ? $remarques : null);

        $vehicule->setKilometrage($km)->setEtat('loue');

        $caution = $reservation->getCaution();
        if ($caution === null) {
            $this->creerCaution($reservation, Caution::STATUT_ENCAISSEE);
        } else {
            $caution->setStatut(Caution::STATUT_ENCAISSEE);
        }

        $this->notifierClient(
            $reservation,
            sprintf('Votre location %s (%s) a démarré.', $reservation->getDossier(), $vehicule->getModele()),
        );
        $this->entityManager->flush();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function enregistrerRetour(Reservation $reservation, array $data, ?\DateTimeImmutable $today = null): void
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);

        if ($reservation->getStatut() !== Reservation::STATUT_EN_COURS) {
            throw new ReservationException('Le retour ne peut être enregistré que pour une location en cours.', 409);
        }

        $vehicule = $reservation->getVehicule();
        if (!$vehicule instanceof Vehicule) {
            throw new ReservationException('Véhicule introuvable.', 404);
        }

        if (!array_key_exists('km', $data) || !is_numeric($data['km'])) {
            throw new ReservationException('Le kilométrage de retour est obligatoire.', 422);
        }
        $km = (int) $data['km'];
        if ($km < 0) {
            throw new ReservationException('Le kilométrage de retour doit être positif.', 422);
        }
        $departKm = $reservation->getDepartKm();
        if ($departKm !== null && $km < $departKm) {
            throw new ReservationException(
                'Le kilométrage de retour ne peut pas être inférieur au kilométrage de départ.',
                422,
            );
        }

        $frais = 0.0;
        if (array_key_exists('frais', $data) && $data['frais'] !== '' && $data['frais'] !== null) {
            if (!is_numeric($data['frais']) || (float) $data['frais'] < 0) {
                throw new ReservationException('Les frais supplémentaires doivent être un nombre positif.', 422);
            }
            $frais = (float) $data['frais'];
        }

        $carburant = isset($data['carburant']) ? trim((string) $data['carburant']) : '';
        $etat = isset($data['etat']) ? trim((string) $data['etat']) : '';

        $reservation
            ->setStatut(Reservation::STATUT_TERMINEE)
            ->setDateRetour($today)
            ->setRetourKm($km)
            ->setRetourCarburant($carburant !== '' ? mb_substr($carburant, 0, 20) : null)
            ->setRetourEtat($etat !== '' ? mb_substr($etat, 0, 30) : null)
            ->setFraisSupplementaires(number_format($frais, 2, '.', ''));

        $vehicule->setKilometrage(max($vehicule->getKilometrage(), $km));
        if (strtolower($vehicule->getEtat()) === 'loue') {
            $vehicule->setEtat('disponible');
        }

        $tech = !empty($data['tech']) && filter_var($data['tech'], \FILTER_VALIDATE_BOOLEAN);
        if ($tech) {
            $note = isset($data['note']) ? trim((string) $data['note']) : '';
            $vehicule->ajouterBesoinTechnique($note !== '' ? $note : 'Besoin technique signalé au retour');
        }

        $penalite = $this->penalites->appliquerRetard($reservation, $today);

        $message = sprintf('Votre location %s (%s) est terminée.', $reservation->getDossier(), $vehicule->getModele());
        if ($penalite !== null && $penalite->getJoursRetard() > 0) {
            $message .= sprintf(
                ' Une pénalité de retard de %d jour(s) s\'élève à %s DH.',
                $penalite->getJoursRetard(),
                number_format((float) $penalite->getMontant(), 2, ',', ' '),
            );
        }
        $this->notifierClient($reservation, $message);
        $this->entityManager->flush();
    }

    public function changerStatut(
        Reservation $reservation,
        string $nouveauStatut,
        ?string $motif = null,
        ?\DateTimeImmutable $today = null,
    ): void {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $ancienStatut = $reservation->getStatut();

        if ($ancienStatut === $nouveauStatut) {
            return;
        }

        $vehicule = $reservation->getVehicule();

        if ($nouveauStatut === Reservation::STATUT_EN_COURS) {
            if ($vehicule instanceof Vehicule) {
                $vehicule->setEtat('loue');
                if ($reservation->getDepartKm() === null) {
                    $reservation->setDepartKm($vehicule->getKilometrage());
                }
            }
            $caution = $reservation->getCaution();
            if ($caution === null) {
                $this->creerCaution($reservation, Caution::STATUT_ENCAISSEE);
            } else {
                $caution->setStatut(Caution::STATUT_ENCAISSEE);
            }
        }

        if ($nouveauStatut === Reservation::STATUT_TERMINEE) {
            if ($reservation->getDateRetour() === null) {
                $reservation->setDateRetour($today);
            }
            if ($vehicule instanceof Vehicule && strtolower($vehicule->getEtat()) === 'loue') {
                $vehicule->setEtat('disponible');
            }
            $this->penalites->appliquerRetard($reservation, $reservation->getDateRetour() ?? $today);
        }

        if ($nouveauStatut === Reservation::STATUT_ANNULEE) {
            $motif = $motif !== null ? trim($motif) : '';
            if ($motif !== '') {
                $reservation->setMotifRefus($motif);
            } elseif ($reservation->getMotifRefus() === null) {
                $reservation->setMotifRefus('Annulée');
            }
            if ($ancienStatut === Reservation::STATUT_EN_COURS && $vehicule instanceof Vehicule && strtolower($vehicule->getEtat()) === 'loue') {
                $vehicule->setEtat('disponible');
            }
        }

        if (
            $ancienStatut === Reservation::STATUT_EN_COURS
            && !in_array($nouveauStatut, [Reservation::STATUT_EN_COURS, Reservation::STATUT_TERMINEE], true)
            && $vehicule instanceof Vehicule
            && strtolower($vehicule->getEtat()) === 'loue'
        ) {
            $vehicule->setEtat('disponible');
        }

        $reservation->setStatut($nouveauStatut);
        $this->notifierClient(
            $reservation,
            sprintf(
                'Le statut de votre réservation %s est maintenant : %s.',
                $reservation->getDossier(),
                Normalisation::statutReservationLabel($nouveauStatut),
            ),
        );
        $this->entityManager->flush();
    }

    private function notifierClient(Reservation $reservation, string $message): void
    {
        $utilisateur = $reservation->getUtilisateur();
        if ($utilisateur !== null) {
            $this->notifications->envoyer($utilisateur, $message);
        }
    }
}
