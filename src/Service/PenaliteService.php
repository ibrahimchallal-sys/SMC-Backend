<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Penalite;
use App\Entity\Reservation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Calcul et enregistrement des pénalités de retard :
 * jours entamés × prix journalier × taux (paramètre `taux_penalite`).
 */
class PenaliteService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Serialiseur $serialiseur,
        private readonly NotificationService $notifications,
    ) {
    }

    public function tauxPenalite(): float
    {
        return $this->serialiseur->tauxPenalite();
    }

    public function joursRetard(Reservation $reservation, ?\DateTimeImmutable $reference = null): int
    {
        $ref = ($reference ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $fin = $reservation->getDateFinPrevue()->setTime(0, 0);

        if ($ref <= $fin) {
            return 0;
        }

        return (int) $fin->diff($ref)->days;
    }

    public function calculerMontant(int $jours, string|float $prixJour, float $taux): string
    {
        return number_format(round($jours * (float) $prixJour * $taux, 2), 2, '.', '');
    }

    /**
     * Crée ou met à jour la pénalité d'une réservation en retard.
     * La pénalité n'est notifiée au client qu'à sa création ou lorsque le
     * nombre de jours de retard augmente.
     */
    public function appliquerRetard(Reservation $reservation, ?\DateTimeImmutable $reference = null): ?Penalite
    {
        $jours = $this->joursRetard($reservation, $reference);
        $penalite = $reservation->getPenalite();

        if ($jours <= 0) {
            return $penalite;
        }

        $estNouvelle = false;
        if (!$penalite instanceof Penalite) {
            $penalite = (new Penalite())
                ->setReservation($reservation)
                ->setJoursRetard($jours)
                ->setTaux(number_format($this->tauxPenalite(), 2, '.', ''))
                ->setStatut(Penalite::STATUT_A_PAYER)
                ->setCreatedAt(new \DateTimeImmutable());
            $this->entityManager->persist($penalite);
            $reservation->setPenalite($penalite);
            $estNouvelle = true;
        }

        $taux = (float) $penalite->getTaux();
        if ($taux <= 0) {
            $taux = $this->tauxPenalite();
            $penalite->setTaux(number_format($taux, 2, '.', ''));
        }

        $montant = $this->calculerMontant($jours, $reservation->getPrixJour(), $taux);
        $joursPrecedents = $penalite->getJoursRetard();

        if ($estNouvelle || $jours > $joursPrecedents) {
            $penalite->setJoursRetard($jours)->setMontant($montant);
            $utilisateur = $reservation->getUtilisateur();
            if ($utilisateur !== null) {
                $this->notifications->envoyer(
                    $utilisateur,
                    $estNouvelle
                        ? sprintf(
                            'Une pénalité de %s DH a été enregistrée pour la réservation %s (%d jour(s) de retard).',
                            number_format((float) $montant, 2, ',', ' '),
                            $reservation->getDossier(),
                            $jours,
                        )
                        : sprintf(
                            'La pénalité de la réservation %s a été mise à jour : %d jour(s) de retard, %s DH.',
                            $reservation->getDossier(),
                            $jours,
                            number_format((float) $montant, 2, ',', ' '),
                        ),
                );
            }
        } elseif ($jours === $joursPrecedents && abs((float) $penalite->getMontant() - (float) $montant) > 0.004) {
            $penalite->setMontant($montant);
        }

        return $penalite;
    }

    /**
     * Détecte toutes les locations en cours dont la date de fin prévue est
     * dépassée et applique/met à jour leur pénalité. Retourne le nombre de
     * dossiers impactés.
     */
    public function detecterRetards(?\DateTimeImmutable $reference = null): int
    {
        $today = ($reference ?? new \DateTimeImmutable('today'))->setTime(0, 0);

        /** @var list<Reservation> $reservations */
        $reservations = $this->entityManager->createQueryBuilder()
            ->select('r', 'v', 'u', 'p')
            ->from(Reservation::class, 'r')
            ->join('r.vehicule', 'v')
            ->join('r.utilisateur', 'u')
            ->leftJoin('r.penalite', 'p')
            ->andWhere('r.statut = :statut')
            ->andWhere('r.dateFinPrevue < :today')
            ->setParameter('statut', Reservation::STATUT_EN_COURS)
            ->setParameter('today', $today)
            ->getQuery()
            ->getResult();

        $impactees = 0;
        foreach ($reservations as $reservation) {
            $avant = $reservation->getPenalite()?->getJoursRetard() ?? 0;
            $penalite = $this->appliquerRetard($reservation, $today);
            if ($penalite !== null && $penalite->getJoursRetard() > $avant) {
                $impactees++;
            }
        }

        if ($impactees > 0) {
            $this->entityManager->flush();
        }

        return $impactees;
    }
}
