<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use App\Exception\ApiException;
use App\Exception\ReservationException;
use App\Repository\ReservationRepository;
use App\Repository\UtilisateurRepository;
use App\Repository\VehiculeRepository;
use App\Service\NotificationService;
use App\Service\ReservationGestionService;
use App\Service\Serialiseur;
use App\Util\Normalisation;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/employe', name: 'api_employe_')]
class EmployeController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Serialiseur $serialiseur,
        private readonly ReservationRepository $reservationRepository,
        private readonly VehiculeRepository $vehiculeRepository,
        private readonly UtilisateurRepository $utilisateurRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly NotificationService $notifications,
        private readonly ReservationGestionService $gestionReservations,
    ) {
    }

    /* ============================================================
       Tableau de bord employé
       ============================================================ */

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function dashboard(): JsonResponse
    {
        $aujourdHui = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $reservations = $this->reservationRepository->findAllWithRelations();
        $vehicules = $this->vehiculeRepository->findAllWithRelations();
        $clients = $this->utilisateurRepository->findByRole(Utilisateur::ROLE_CLIENT);

        $reservationsGestion = array_map($this->serialiseur->reservationGestion(...), $reservations);
        $vehiculesGestion = array_map($this->serialiseur->vehiculeGestion(...), $vehicules);
        $clientsGestion = array_map($this->serialiseur->utilisateurGestion(...), $clients);

        $alertes = [];
        foreach ($vehiculesGestion as $vehicule) {
            if ($vehicule['alertes'] !== []) {
                $alertes[] = [
                    'vehicule_id' => $vehicule['id'],
                    'vehicule' => $vehicule['modele'],
                    'plaque' => $vehicule['matricule'],
                    'alertes' => $vehicule['alertes'],
                ];
            }
        }

        $compter = static function (callable $filtre) use ($reservations): int {
            $total = 0;
            foreach ($reservations as $reservation) {
                if ($filtre($reservation)) {
                    $total++;
                }
            }

            return $total;
        };
        $aujourdHuiObjet = new \DateTimeImmutable('today');

        $kpis = [
            'a_confirmer' => $compter(static fn (Reservation $r): bool => $r->getStatut() === Reservation::STATUT_EN_ATTENTE),
            'sorties_aujourdhui' => $compter(static fn (Reservation $r): bool => $r->getDateDebut() == $aujourdHuiObjet
                && in_array($r->getStatut(), [Reservation::STATUT_CONFIRMEE, Reservation::STATUT_EN_COURS, Reservation::STATUT_TERMINEE], true)),
            'departs_a_enregistrer' => $compter(static fn (Reservation $r): bool => $r->getDateDebut() == $aujourdHuiObjet
                && $r->getStatut() === Reservation::STATUT_CONFIRMEE),
            'retours_aujourdhui' => $compter(static fn (Reservation $r): bool => $r->getDateFinPrevue() == $aujourdHuiObjet
                && in_array($r->getStatut(), [Reservation::STATUT_EN_COURS, Reservation::STATUT_TERMINEE], true)),
            'retours_a_enregistrer' => $compter(static fn (Reservation $r): bool => $r->getDateFinPrevue() == $aujourdHuiObjet
                && $r->getStatut() === Reservation::STATUT_EN_COURS),
            'alertes_entretien' => count($alertes),
        ];

        return $this->json([
            'aujourd_hui' => $aujourdHui,
            'reservations' => $reservationsGestion,
            'vehicules' => $vehiculesGestion,
            'clients' => $clientsGestion,
            'alertes' => $alertes,
            'kpis' => $kpis,
        ]);
    }

    #[Route('/reservations', name: 'reservations_list', methods: ['GET'])]
    public function reservationsList(): JsonResponse
    {
        return $this->json(array_map(
            $this->serialiseur->reservationGestion(...),
            $this->reservationRepository->findAllWithRelations(),
        ));
    }

    #[Route('/vehicules', name: 'vehicules_list', methods: ['GET'])]
    public function vehiculesList(): JsonResponse
    {
        $vehicules = $this->vehiculeRepository->findAllWithRelations();

        return $this->json(array_map($this->serialiseur->vehiculeGestion(...), $vehicules));
    }

    /* ============================================================
       Cycle de vie d'une réservation
       ============================================================ */

    #[Route('/reservations/{id}/confirmer', name: 'reservations_confirmer', methods: ['POST', 'PATCH'])]
    public function confirmer(string $id): JsonResponse
    {
        $reservation = $this->reservationRepository->findOneWithRelations($id);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->gestionReservations->confirmer($reservation);
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Réservation confirmée.',
            'reservation' => $this->serialiseur->reservationGestion($reservation),
        ]);
    }

    #[Route('/reservations/{id}/refuser', name: 'reservations_refuser', methods: ['POST', 'PATCH'])]
    public function refuser(string $id, Request $request): JsonResponse
    {
        $reservation = $this->reservationRepository->findOneWithRelations($id);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->gestionReservations->refuser($reservation, (string) ($data['motif'] ?? $data['motif_refus'] ?? ''));
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Réservation refusée.',
            'reservation' => $this->serialiseur->reservationGestion($reservation),
        ]);
    }

    #[Route('/reservations/{id}/depart', name: 'reservations_depart', methods: ['POST', 'PATCH'])]
    public function depart(string $id, Request $request): JsonResponse
    {
        $reservation = $this->reservationRepository->findOneWithRelations($id);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->gestionReservations->enregistrerDepart($reservation, $data);
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Départ enregistré.',
            'reservation' => $this->serialiseur->reservationGestion($reservation),
        ]);
    }

    #[Route('/reservations/{id}/retour', name: 'reservations_retour', methods: ['POST', 'PATCH'])]
    public function retour(string $id, Request $request): JsonResponse
    {
        $reservation = $this->reservationRepository->findOneWithRelations($id);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->gestionReservations->enregistrerRetour($reservation, $data);
        } catch (ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Retour enregistré. Contrat clôturé.',
            'reservation' => $this->serialiseur->reservationGestion($reservation),
        ]);
    }

    #[Route('/calendrier', name: 'calendrier', methods: ['GET'])]
    public function calendrier(Request $request): JsonResponse
    {
        $debut = Normalisation::date((string) $request->query->get('debut', ''));
        $fin = Normalisation::date((string) $request->query->get('fin', ''));

        $evenements = [];
        foreach ($this->reservationRepository->findAllWithRelations() as $reservation) {
            if (!in_array($reservation->getStatut(), [
                Reservation::STATUT_CONFIRMEE,
                Reservation::STATUT_EN_COURS,
                Reservation::STATUT_TERMINEE,
            ], true)) {
                continue;
            }
            $reservationSerialisee = $this->serialiseur->reservationGestion($reservation);
            $dateDebut = $reservation->getDateDebut();
            $dateFin = $reservation->getDateFinPrevue();

            if ($debut !== null && $dateFin < $debut) {
                continue;
            }
            if ($fin !== null && $dateDebut > $fin) {
                continue;
            }

            $base = [
                'reservation_id' => $reservation->getId()?->toRfc4122(),
                'dossier' => $reservation->getDossier(),
                'client' => $reservation->getUtilisateur()?->getNom(),
                'statut' => Normalisation::statutReservationCompact($reservation->getStatut()),
                'reservation' => $reservationSerialisee,
            ];
            $evenements[] = $base + [
                'id' => $reservation->getId()?->toRfc4122() . '-sortie',
                'type' => 'sortie',
                'date' => $dateDebut->format('Y-m-d'),
            ];
            $evenements[] = $base + [
                'id' => $reservation->getId()?->toRfc4122() . '-retour',
                'type' => 'retour',
                'date' => $dateFin->format('Y-m-d'),
            ];
        }

        usort($evenements, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $this->json([
            'debut' => $debut?->format('Y-m-d'),
            'fin' => $fin?->format('Y-m-d'),
            'evenements' => $evenements,
        ]);
    }

    /* ============================================================
       Comptes clients
       ============================================================ */

    #[Route('/clients', name: 'clients_list', methods: ['GET'])]
    public function clientsList(Request $request): JsonResponse
    {
        $statut = Normalisation::sansAccents((string) $request->query->get('statut', ''));
        $recherche = Normalisation::sansAccents((string) $request->query->get('q', $request->query->get('recherche', '')));

        $clients = array_map($this->serialiseur->utilisateurGestion(...), $this->utilisateurRepository->findByRole(Utilisateur::ROLE_CLIENT));

        $clients = array_values(array_filter($clients, static function (array $client) use ($statut, $recherche): bool {
            if (in_array($statut, ['actif', 'inactif'], true)) {
                if (($statut === 'actif') !== $client['actif']) {
                    return false;
                }
            }
            if ($recherche !== '') {
                $texte = Normalisation::sansAccents(implode(' ', [$client['nom'], $client['email'] ?? '', $client['tel'] ?? '']));
                if (!str_contains($texte, $recherche)) {
                    return false;
                }
            }

            return true;
        }));

        return $this->json($clients);
    }

    #[Route('/clients', name: 'clients_creer', methods: ['POST'])]
    public function clientCreer(Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $client = (new Utilisateur())->setRole(Utilisateur::ROLE_CLIENT);
            $this->appliquerDonneesClient($client, $data, true);
            $this->entityManager->persist($client);
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Un compte utilise déjà cette adresse e-mail.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            ['message' => 'Compte client créé.', 'client' => $this->serialiseur->utilisateurGestion($client)],
            Response::HTTP_CREATED,
        );
    }

    #[Route('/clients/{id}', name: 'clients_modifier', methods: ['PATCH', 'PUT'])]
    public function clientModifier(string $id, Request $request): JsonResponse
    {
        $client = $this->trouverClient($id);
        if (!$client instanceof Utilisateur) {
            return $this->json(['error' => 'Compte client introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->appliquerDonneesClient($client, $data, false);
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Un compte utilise déjà cette adresse e-mail.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json([
            'message' => 'Compte client mis à jour.',
            'client' => $this->serialiseur->utilisateurGestion($client),
        ]);
    }

    #[Route('/clients/{id}/basculer', name: 'clients_basculer', methods: ['POST', 'PATCH'])]
    public function clientBasculer(string $id): JsonResponse
    {
        $client = $this->trouverClient($id);
        if (!$client instanceof Utilisateur) {
            return $this->json(['error' => 'Compte client introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $client->setActif(!$client->isActif());
        $this->entityManager->flush();

        return $this->json([
            'message' => $client->isActif() ? 'Compte client réactivé.' : 'Compte client désactivé.',
            'client' => $this->serialiseur->utilisateurGestion($client),
        ]);
    }

    #[Route('/clients/{id}', name: 'clients_supprimer', methods: ['DELETE'])]
    public function clientSupprimer(string $id): JsonResponse
    {
        $client = $this->trouverClient($id);
        if (!$client instanceof Utilisateur) {
            return $this->json(['error' => 'Compte client introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($this->reservationRepository->countForUtilisateur($client) > 0) {
            return $this->json(
                ['error' => 'Impossible de supprimer ce compte : des réservations y sont rattachées.'],
                Response::HTTP_CONFLICT,
            );
        }

        try {
            $this->entityManager->remove($client);
            $this->entityManager->flush();
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(
                    ['error' => 'Impossible de supprimer ce compte : des données y sont rattachées.'],
                    Response::HTTP_CONFLICT,
                );
            }
            throw $exception;
        }

        return $this->json(['message' => 'Compte client supprimé.']);
    }

    private function trouverClient(string $id): ?Utilisateur
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $utilisateur = $this->utilisateurRepository->find($id);
        if (!$utilisateur instanceof Utilisateur || $utilisateur->getRole() !== Utilisateur::ROLE_CLIENT) {
            return null;
        }

        return $utilisateur;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function appliquerDonneesClient(Utilisateur $client, array $data, bool $creation): void
    {
        if ($creation || array_key_exists('nom', $data)) {
            $nom = trim((string) ($data['nom'] ?? ''));
            if (mb_strlen($nom) < 2) {
                throw new ApiException('Le nom complet est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (mb_strlen($nom) > 100) {
                throw new ApiException('Le nom complet ne doit pas dépasser 100 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $client->setNom($nom);
        }

        if ($creation || array_key_exists('email', $data)) {
            $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
            if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
                throw new ApiException('Saisissez une adresse e-mail valide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if ($this->utilisateurRepository->emailDejaUtilise($email, $client->getId()?->toRfc4122())) {
                throw new ApiException('Un compte utilise déjà cette adresse e-mail.', Response::HTTP_CONFLICT);
            }
            $client->setEmail($email);
        }

        if (array_key_exists('tel', $data) || array_key_exists('telephone', $data)) {
            $tel = trim((string) ($data['tel'] ?? $data['telephone'] ?? ''));
            if (mb_strlen($tel) > 20) {
                throw new ApiException('Le numéro de téléphone ne doit pas dépasser 20 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $client->setTelephone($tel !== '' ? $tel : null);
        }

        if (array_key_exists('actif', $data)) {
            $client->setActif((bool) $data['actif']);
        } elseif (array_key_exists('statut', $data)) {
            $statut = Normalisation::sansAccents((string) $data['statut']);
            $client->setActif(!in_array($statut, ['inactif', 'inactive', 'desactive', 'desactivee', 'false', '0'], true));
        } elseif ($creation) {
            $client->setActif(true);
        }

        $motDePasse = $data['mdp'] ?? $data['password'] ?? null;
        if ($creation) {
            if (!is_string($motDePasse) || strlen($motDePasse) < 8) {
                throw new ApiException('Le mot de passe doit contenir au moins 8 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (strlen($motDePasse) > 4096) {
                throw new ApiException('Le mot de passe est trop long.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $client->setMotDePasseHash($this->passwordHasher->hashPassword($client, $motDePasse));
            $client->setCreatedAt(new \DateTimeImmutable());
        } elseif (is_string($motDePasse) && $motDePasse !== '') {
            if (strlen($motDePasse) < 8) {
                throw new ApiException('Le mot de passe doit contenir au moins 8 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (strlen($motDePasse) > 4096) {
                throw new ApiException('Le mot de passe est trop long.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $client->setMotDePasseHash($this->passwordHasher->hashPassword($client, $motDePasse));
        }
    }

    /* ============================================================
       Entretien des véhicules
       ============================================================ */

    #[Route('/vehicules/{id}/entretenir', name: 'vehicules_entretenir', methods: ['POST', 'PATCH'])]
    public function entretenir(string $id): JsonResponse
    {
        $vehicule = $this->vehiculeRepository->findOneWithRelations($id);
        if (!$vehicule instanceof Vehicule) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $vehicule
            ->setProchaineVidange($vehicule->getKilometrage() + 10000)
            ->setBesoinsTechniques([]);
        $this->entityManager->flush();

        return $this->json([
            'message' => sprintf('%s marqué comme entretenu.', $vehicule->getModele()),
            'vehicule' => $this->serialiseur->vehiculeGestion($vehicule),
        ]);
    }

    #[Route('/vehicules/{id}/signaler', name: 'vehicules_signaler', methods: ['POST'])]
    public function signaler(string $id, Request $request): JsonResponse
    {
        $vehicule = $this->vehiculeRepository->findOneWithRelations($id);
        if (!$vehicule instanceof Vehicule) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $note = trim((string) ($data['note'] ?? $data['besoin'] ?? ''));
        if ($note === '') {
            return $this->json(['error' => 'Le besoin technique à signaler est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $vehicule->ajouterBesoinTechnique(mb_substr($note, 0, 255));
        $this->entityManager->flush();

        return $this->json([
            'message' => 'Besoin technique signalé.',
            'vehicule' => $this->serialiseur->vehiculeGestion($vehicule),
        ]);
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

    private function estViolationContrainte(DbalException $exception): bool
    {
        for ($courante = $exception; $courante !== null; $courante = $courante->getPrevious()) {
            if ($courante instanceof \Doctrine\DBAL\Exception\ConstraintViolationException) {
                return true;
            }
        }

        return false;
    }
}
