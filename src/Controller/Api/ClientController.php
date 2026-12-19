<?php

namespace App\Controller\Api;

use App\Entity\Notification;
use App\Entity\Parametre;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use App\Exception\ReservationException;
use App\Repository\NotificationRepository;
use App\Repository\ParametreRepository;
use App\Repository\ReservationRepository;
use App\Repository\VehiculeRepository;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Espace client : toutes les routes portent l'id du client dans l'URL, mais
 * l'identité fait TOUJOURS foi depuis le JWT (session active). Si l'id de l'URL
 * ne correspond pas à celui du jeton, la requête est refusée (403).
 */
#[Route('/api/client', name: 'api_client_')]
class ClientController extends AbstractController
{
    private const STATUTS_MODIFIABLES = [
        Reservation::STATUT_EN_ATTENTE,
        Reservation::STATUT_CONFIRMEE,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ReservationRepository $reservationRepository,
        private readonly NotificationRepository $notificationRepository,
        private readonly VehiculeRepository $vehiculeRepository,
        private readonly ParametreRepository $parametreRepository,
    ) {
    }

    /**
     * Tout l'espace client : profil, réservations, notifications, paramètres et KPI.
     */
    #[Route('/{id}/dashboard', name: 'dashboard', methods: ['GET'])]
    public function dashboard(string $id, #[CurrentUser] ?Utilisateur $utilisateur): JsonResponse
    {
        if (($refus = $this->verifierAcces($id, $utilisateur)) !== null) {
            return $refus;
        }
        /** @var Utilisateur $utilisateur */

        $tauxPenalite = $this->tauxPenalite();
        $reservations = $this->reservationRepository->findByUtilisateurWithRelations($utilisateur);
        $notifications = $this->notificationRepository->findByUtilisateur($utilisateur);
        $vehicules = $this->vehiculeRepository->findAllDisponiblesPourClient();

        $reservationsSerialisees = array_map(
            fn (Reservation $reservation): array => $this->serialiserReservation($reservation, $tauxPenalite),
            $reservations,
        );
        $notificationsSerialisees = array_map(
            fn (Notification $notification): array => $this->serialiserNotification($notification),
            $notifications,
        );
        $vehiculesSerialises = array_map(
            fn (Vehicule $vehicule): array => $this->serialiserVehicule($vehicule),
            $vehicules,
        );

        $aujourdHui = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $enCours = 0;
        $aVenir = 0;
        $totalDepense = 0.0;

        foreach ($reservationsSerialisees as $reservation) {
            $statut = $reservation['statut'];
            if ($statut === Reservation::STATUT_EN_COURS) {
                $enCours++;
                $totalDepense += (float) ($reservation['montant'] ?? 0);
            } elseif (in_array($statut, self::STATUTS_MODIFIABLES, true)) {
                if (strcmp((string) $reservation['date_debut'], $aujourdHui) >= 0) {
                    $aVenir++;
                }
            } elseif ($statut === Reservation::STATUT_TERMINEE) {
                $totalDepense += (float) ($reservation['montant'] ?? 0);
                $totalDepense += (float) ($reservation['penalite']['montant'] ?? 0);
            }
        }

        $nonLues = count(array_filter(
            $notificationsSerialisees,
            static fn (array $notification): bool => $notification['lue'] === false,
        ));

        return $this->json([
            'utilisateur' => $this->serialiserUtilisateur($utilisateur),
            'taux_penalite' => $tauxPenalite,
            'aujourd_hui' => $aujourdHui,
            'reservations' => $reservationsSerialisees,
            'notifications' => $notificationsSerialisees,
            'vehicules' => $vehiculesSerialises,
            'kpis' => [
                'en_cours' => $enCours,
                'a_venir' => $aVenir,
                'total_depense' => round($totalDepense, 2),
                'points_fidelite' => (int) floor($totalDepense / 10),
                'non_lues' => $nonLues,
            ],
        ]);
    }

    /**
     * Créer une réservation (statut initial `en_attente`) pour le client connecté.
     * Body JSON : { vehicule_id, date_debut, date_fin_prevue } (YYYY-MM-DD).
     * Verrouille la ligne du véhicule (SELECT ... FOR UPDATE) dans une transaction
     * et vérifie l'absence de chevauchement avant insertion.
     */
    #[Route('/{id}/reservations', name: 'reservations_creer', methods: ['POST'])]
    public function creerReservation(string $id, Request $request, #[CurrentUser] ?Utilisateur $utilisateur): JsonResponse
    {
        if (($refus = $this->verifierAcces($id, $utilisateur)) !== null) {
            return $refus;
        }
        /** @var Utilisateur $utilisateur */

        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $erreurs = [];
        $vehiculeId = trim((string) ($data['vehicule_id'] ?? ''));
        if (!Uuid::isValid($vehiculeId)) {
            $erreurs['vehicule_id'] = 'Véhicule invalide.';
        }
        $dates = $this->validerDates($data, $erreurs);
        if ($erreurs !== [] || $dates === null) {
            return $this->json(['error' => 'Données invalides.', 'errors' => $erreurs], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        [$debut, $fin] = $dates;

        try {
            $reservation = $this->entityManager->wrapInTransaction(
                function () use ($utilisateur, $vehiculeId, $debut, $fin): Reservation {
                    $vehicule = $this->vehiculeRepository->verrouiller($vehiculeId);
                    if (!$vehicule instanceof Vehicule) {
                        throw new ReservationException('Véhicule introuvable.', Response::HTTP_NOT_FOUND);
                    }
                    if (strtolower($vehicule->getEtat()) !== 'disponible') {
                        throw new ReservationException('Ce véhicule n’est pas disponible à la réservation.', Response::HTTP_CONFLICT);
                    }
                    if ($this->reservationRepository->existeChevauchement($vehicule, $debut, $fin)) {
                        throw new ReservationException('Ce véhicule est déjà réservé sur cette période.', Response::HTTP_CONFLICT);
                    }

                    $reservation = (new Reservation())
                        ->setUtilisateur($utilisateur)
                        ->setVehicule($vehicule)
                        ->setDateDebut($debut)
                        ->setDateFinPrevue($fin)
                        ->setStatut(Reservation::STATUT_EN_ATTENTE)
                        ->setPrixJour($vehicule->getPrixJour())
                        ->setCreatedAt(new \DateTimeImmutable());

                    $this->entityManager->persist($reservation);
                    $this->ajouterNotification(
                        $utilisateur,
                        sprintf(
                            'Votre réservation pour %s du %s au %s est en attente de confirmation.',
                            $vehicule->getModele(),
                            $debut->format('d/m/Y'),
                            $fin->format('d/m/Y'),
                        ),
                    );
                    $this->entityManager->flush();
                    // Recharge la ligne pour récupérer `montant` calculé par PostgreSQL.
                    $this->entityManager->refresh($reservation);

                    return $reservation;
                },
            );
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationChevauchement($exception)) {
                return $this->json(['error' => 'Ce véhicule est déjà réservé sur cette période.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            [
                'message' => 'Réservation créée. Elle est en attente de confirmation.',
                'reservation' => $this->serialiserReservation($reservation, $this->tauxPenalite()),
            ],
            Response::HTTP_CREATED,
        );
    }

    /**
     * Modifier les dates d'une réservation du client (en attente ou confirmée uniquement).
     */
    #[Route('/{id}/reservations/{reservationId}', name: 'reservations_modifier', methods: ['PATCH'])]
    public function modifierReservation(
        string $id,
        string $reservationId,
        Request $request,
        #[CurrentUser] ?Utilisateur $utilisateur,
    ): JsonResponse {
        if (($refus = $this->verifierAcces($id, $utilisateur)) !== null) {
            return $refus;
        }
        /** @var Utilisateur $utilisateur */

        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $erreurs = [];
        $dates = $this->validerDates($data, $erreurs);
        if ($erreurs !== [] || $dates === null) {
            return $this->json(['error' => 'Données invalides.', 'errors' => $erreurs], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        [$debut, $fin] = $dates;

        $reservation = $this->reservationRepository->findOneByUtilisateurEtId($utilisateur, $reservationId);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $vehiculeId = $reservation->getVehicule()?->getId()?->toRfc4122();
        if ($vehiculeId === null) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $reservation = $this->entityManager->wrapInTransaction(
                function () use ($utilisateur, $reservationId, $vehiculeId, $debut, $fin): Reservation {
                    $vehicule = $this->vehiculeRepository->verrouiller($vehiculeId);
                    if (!$vehicule instanceof Vehicule) {
                        throw new ReservationException('Véhicule introuvable.', Response::HTTP_NOT_FOUND);
                    }

                    // Relecture fraîche une fois le verrou obtenu (l'état a pu changer entre-temps).
                    $fraiche = $this->reservationRepository->findOneByUtilisateurEtId($utilisateur, $reservationId, true);
                    if (!$fraiche instanceof Reservation) {
                        throw new ReservationException('Réservation introuvable.', Response::HTTP_NOT_FOUND);
                    }
                    if (!in_array($fraiche->getStatut(), self::STATUTS_MODIFIABLES, true)) {
                        throw new ReservationException(
                            'Seules les réservations en attente ou confirmées peuvent être modifiées.',
                            Response::HTTP_CONFLICT,
                        );
                    }
                    if ($this->reservationRepository->existeChevauchement($vehicule, $debut, $fin, $fraiche->getId())) {
                        throw new ReservationException('Ce véhicule est déjà réservé sur cette période.', Response::HTTP_CONFLICT);
                    }

                    $fraiche
                        ->setDateDebut($debut)
                        ->setDateFinPrevue($fin);

                    $this->ajouterNotification(
                        $utilisateur,
                        sprintf(
                            'Votre réservation pour %s a été modifiée : du %s au %s.',
                            $vehicule->getModele(),
                            $debut->format('d/m/Y'),
                            $fin->format('d/m/Y'),
                        ),
                    );
                    $this->entityManager->flush();
                    // Recharge la ligne pour récupérer `montant` recalculé par PostgreSQL.
                    $this->entityManager->refresh($fraiche);

                    return $fraiche;
                },
            );
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationChevauchement($exception)) {
                return $this->json(['error' => 'Ce véhicule est déjà réservé sur cette période.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json([
            'message' => 'Réservation modifiée.',
            'reservation' => $this->serialiserReservation($reservation, $this->tauxPenalite()),
        ]);
    }

    /**
     * Annuler une réservation du client (en attente ou confirmée uniquement).
     */
    #[Route('/{id}/reservations/{reservationId}/annuler', name: 'reservations_annuler', methods: ['POST'])]
    public function annulerReservation(
        string $id,
        string $reservationId,
        #[CurrentUser] ?Utilisateur $utilisateur,
    ): JsonResponse {
        if (($refus = $this->verifierAcces($id, $utilisateur)) !== null) {
            return $refus;
        }
        /** @var Utilisateur $utilisateur */

        $reservation = $this->reservationRepository->findOneByUtilisateurEtId($utilisateur, $reservationId);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $vehiculeId = $reservation->getVehicule()?->getId()?->toRfc4122();
        if ($vehiculeId === null) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $reservation = $this->entityManager->wrapInTransaction(
                function () use ($utilisateur, $reservationId, $vehiculeId): Reservation {
                    $vehicule = $this->vehiculeRepository->verrouiller($vehiculeId);
                    if (!$vehicule instanceof Vehicule) {
                        throw new ReservationException('Véhicule introuvable.', Response::HTTP_NOT_FOUND);
                    }

                    $fraiche = $this->reservationRepository->findOneByUtilisateurEtId($utilisateur, $reservationId, true);
                    if (!$fraiche instanceof Reservation) {
                        throw new ReservationException('Réservation introuvable.', Response::HTTP_NOT_FOUND);
                    }
                    if (!in_array($fraiche->getStatut(), self::STATUTS_MODIFIABLES, true)) {
                        throw new ReservationException('Cette réservation ne peut plus être annulée.', Response::HTTP_CONFLICT);
                    }

                    $fraiche->setStatut(Reservation::STATUT_ANNULEE);
                    $this->ajouterNotification(
                        $utilisateur,
                        sprintf(
                            'Votre réservation pour %s du %s au %s a été annulée.',
                            $vehicule->getModele(),
                            $fraiche->getDateDebut()->format('d/m/Y'),
                            $fraiche->getDateFinPrevue()->format('d/m/Y'),
                        ),
                    );
                    $this->entityManager->flush();

                    return $fraiche;
                },
            );
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Réservation annulée.',
            'reservation' => $this->serialiserReservation($reservation, $this->tauxPenalite()),
        ]);
    }

    /**
     * Marquer toutes les notifications du client connecté comme lues.
     */
    #[Route('/{id}/notifications/lire', name: 'notifications_lire', methods: ['POST'])]
    public function marquerNotificationsLues(string $id, #[CurrentUser] ?Utilisateur $utilisateur): JsonResponse
    {
        if (($refus = $this->verifierAcces($id, $utilisateur)) !== null) {
            return $refus;
        }
        /** @var Utilisateur $utilisateur */

        $misesAJour = $this->notificationRepository->marquerToutesLues($utilisateur);
        if ($misesAJour > 0) {
            $this->entityManager->flush();
        }

        return $this->json([
            'message' => 'Notifications marquées comme lues.',
            'mises_a_jour' => $misesAJour,
        ]);
    }

    /**
     * Contrôle d'accès : l'id de l'URL doit être celui de l'utilisateur du JWT.
     */
    private function verifierAcces(string $id, ?Utilisateur $utilisateur): ?JsonResponse
    {
        if (!$utilisateur instanceof Utilisateur) {
            return $this->json(['error' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $idUtilisateur = $utilisateur->getId();
        if (!Uuid::isValid($id) || $idUtilisateur === null || !Uuid::fromString($id)->equals($idUtilisateur)) {
            return $this->json(
                ['error' => 'Accès refusé : vous ne pouvez consulter que votre propre espace client.'],
                Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lireJson(Request $request): ?array
    {
        try {
            $data = json_decode($request->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $erreurs
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    private function validerDates(array $data, array &$erreurs): ?array
    {
        $debut = $this->parserDate(trim((string) ($data['date_debut'] ?? '')));
        if ($debut === null) {
            $erreurs['date_debut'] = 'La date de début doit être au format YYYY-MM-DD.';
        }

        $fin = $this->parserDate(trim((string) ($data['date_fin_prevue'] ?? '')));
        if ($fin === null) {
            $erreurs['date_fin_prevue'] = 'La date de fin doit être au format YYYY-MM-DD.';
        }

        if ($debut === null || $fin === null) {
            return null;
        }

        if ($fin <= $debut) {
            $erreurs['date_fin_prevue'] = 'La date de fin doit être postérieure à la date de début.';
        }

        if ($debut < new \DateTimeImmutable('today')) {
            $erreurs['date_debut'] = 'La date de début ne peut pas être dans le passé.';
        }

        if ($erreurs !== []) {
            return null;
        }

        return [$debut, $fin];
    }

    private function parserDate(string $valeur): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);

        return $date !== false && $date->format('Y-m-d') === $valeur ? $date : null;
    }

    private function tauxPenalite(): float
    {
        $parametre = $this->parametreRepository->find(Parametre::SINGLETON_ID);

        return $parametre instanceof Parametre ? (float) $parametre->getTauxPenalite() : 1.5;
    }

    /**
     * Estimation en direct du retard d'une location en cours (jours entamés après
     * la date de fin prévue). La pénalité définitive est enregistrée par le scheduler.
     */
    private function joursRetardEstime(Reservation $reservation): int
    {
        $fin = $reservation->getDateFinPrevue();
        $aujourdHui = new \DateTimeImmutable('today');

        if ($aujourdHui <= $fin) {
            return 0;
        }

        return (int) $fin->diff($aujourdHui)->days;
    }

    private function ajouterNotification(Utilisateur $utilisateur, string $message): void
    {
        $notification = (new Notification())
            ->setUtilisateur($utilisateur)
            ->setMessage($message)
            ->setLue(false)
            ->setDateEnvoi(new \DateTimeImmutable());

        $this->entityManager->persist($notification);
    }

    private function estViolationChevauchement(DbalException $exception): bool
    {
        for ($courante = $exception; $courante !== null; $courante = $courante->getPrevious()) {
            if ($courante instanceof DriverException && $courante->getSQLState() === '23P01') {
                return true;
            }
            if (str_contains($courante->getMessage(), 'pas_de_chevauchement_reservations')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function serialiserReservation(Reservation $reservation, float $tauxPenalite): array
    {
        $penalite = $reservation->getPenalite();
        $penaliteSerialisee = null;

        if ($penalite !== null) {
            $penaliteSerialisee = [
                'jours_retard' => $penalite->getJoursRetard(),
                'montant' => (float) $penalite->getMontant(),
                'estimee' => false,
            ];
        } elseif ($reservation->getStatut() === Reservation::STATUT_EN_COURS) {
            $joursRetard = $this->joursRetardEstime($reservation);
            if ($joursRetard > 0) {
                $penaliteSerialisee = [
                    'jours_retard' => $joursRetard,
                    'montant' => round($joursRetard * (float) $reservation->getPrixJour() * $tauxPenalite, 2),
                    'estimee' => true,
                ];
            }
        }

        $caution = $reservation->getCaution();

        return [
            'id' => $reservation->getId()?->toRfc4122(),
            'date_debut' => $reservation->getDateDebut()->format('Y-m-d'),
            'date_fin_prevue' => $reservation->getDateFinPrevue()->format('Y-m-d'),
            'date_retour' => $reservation->getDateRetour()?->format('Y-m-d'),
            'statut' => $reservation->getStatut(),
            'prix_jour' => (float) $reservation->getPrixJour(),
            'montant' => $reservation->getMontant() !== null
                ? (float) $reservation->getMontant()
                : round($reservation->getNombreJours() * (float) $reservation->getPrixJour(), 2),
            'nombre_jours' => $reservation->getNombreJours(),
            'created_at' => $reservation->getCreatedAt()?->format(\DATE_ATOM),
            'vehicule' => $this->serialiserVehicule($reservation->getVehicule()),
            'penalite' => $penaliteSerialisee,
            'caution' => $caution !== null ? [
                'montant' => (float) $caution->getMontant(),
                'statut' => $caution->getStatut(),
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serialiserVehicule(?Vehicule $vehicule): ?array
    {
        if (!$vehicule instanceof Vehicule) {
            return null;
        }

        return [
            'id' => $vehicule->getId()?->toRfc4122(),
            'matricule' => $vehicule->getMatricule(),
            'modele' => $vehicule->getModele(),
            'marque' => $vehicule->getMarque()?->getNom(),
            'categorie' => $vehicule->getCategorie()?->getDescription(),
            'image_url' => $vehicule->getImageUrl(),
            'prix_jour' => (float) $vehicule->getPrixJour(),
            'etat' => $vehicule->getEtat(),
            'type_carburant' => $vehicule->getTypeCarburant(),
            'boite_vitesse' => $vehicule->getBoiteVitesse(),
            'type_voiture' => $vehicule->getTypeVoiture(),
            'kilometrage' => $vehicule->getKilometrage(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serialiserNotification(Notification $notification): array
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
    private function serialiserUtilisateur(Utilisateur $utilisateur): array
    {
        return [
            'id' => $utilisateur->getId()?->toRfc4122(),
            'nom' => $utilisateur->getNom(),
            'email' => $utilisateur->getEmail(),
            'telephone' => $utilisateur->getTelephone(),
            'role' => $utilisateur->getRole(),
            'roles' => $utilisateur->getRoles(),
            'created_at' => $utilisateur->getCreatedAt()?->format(\DATE_ATOM),
        ];
    }
}
