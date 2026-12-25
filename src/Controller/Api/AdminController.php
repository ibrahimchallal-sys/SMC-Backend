<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Caution;
use App\Entity\Categorie;
use App\Entity\Marque;
use App\Entity\Parametre;
use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\TypeCarburant;
use App\Entity\BoiteVitesse;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use App\Exception\ApiException;
use App\Repository\BoiteVitesseRepository;
use App\Repository\CautionRepository;
use App\Repository\CategorieRepository;
use App\Repository\MarqueRepository;
use App\Repository\ParametreRepository;
use App\Repository\PenaliteRepository;
use App\Repository\ReservationRepository;
use App\Repository\TypeCarburantRepository;
use App\Repository\UtilisateurRepository;
use App\Repository\VehiculeRepository;
use App\Service\NotificationService;
use App\Service\PenaliteService;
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

#[Route('/api/admin', name: 'api_admin_')]
class AdminController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Serialiseur $serialiseur,
        private readonly ReservationRepository $reservationRepository,
        private readonly VehiculeRepository $vehiculeRepository,
        private readonly UtilisateurRepository $utilisateurRepository,
        private readonly CategorieRepository $categorieRepository,
        private readonly MarqueRepository $marqueRepository,
        private readonly CautionRepository $cautionRepository,
        private readonly PenaliteRepository $penaliteRepository,
        private readonly ParametreRepository $parametreRepository,
        private readonly TypeCarburantRepository $typeCarburantRepository,
        private readonly BoiteVitesseRepository $boiteVitesseRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly NotificationService $notifications,
        private readonly PenaliteService $penalites,
        private readonly ReservationGestionService $gestionReservations,
    ) {
    }

    /* ============================================================
       Tableau de bord
       ============================================================ */

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function dashboard(): JsonResponse
    {
        $taux = $this->serialiseur->tauxPenalite();
        $vehicules = $this->vehiculeRepository->findAllWithRelations();
        $utilisateurs = $this->utilisateurRepository->findAllOrdered();
        $reservations = $this->reservationRepository->findAllWithRelations();
        $categories = $this->categorieRepository->findBy([], ['nom' => 'ASC']);
        $marques = $this->marqueRepository->findBy([], ['nom' => 'ASC']);
        $cautions = $this->cautionRepository->findAllAvecRelations();
        $penalites = $this->penaliteRepository->findAllAvecRelations();

        $compteurs = $this->compterLocationsParVehicule($reservations);
        $vehiculesGestion = array_map(
            fn (Vehicule $v): array => $this->serialiseur->vehiculeGestion($v, $compteurs[$v->getId()?->toRfc4122() ?? ''] ?? 0),
            $vehicules,
        );
        $reservationsGestion = array_map($this->serialiseur->reservationGestion(...), $reservations);
        $cautionsGestion = array_map($this->serialiseur->cautionGestion(...), $cautions);
        $penalitesGestion = array_map($this->serialiseur->penaliteGestion(...), $penalites);
        $finances = $this->serialiseur->finances($reservations, $penalites, 12);

        $revenusAnnee = 0.0;
        $locationsAnnee = 0;
        foreach ($finances as $mois) {
            $revenusAnnee += (float) $mois['revenus'];
            $locationsAnnee += (int) $mois['locations'];
        }
        $penalitesPayees = 0.0;
        foreach ($penalites as $penalite) {
            if ($penalite->getStatut() === Penalite::STATUT_PAYEE) {
                $penalitesPayees += (float) $penalite->getMontant();
            }
        }
        $meilleurMois = null;
        foreach ($finances as $mois) {
            if ($meilleurMois === null || $mois['revenus'] > $meilleurMois['revenus']) {
                $meilleurMois = $mois;
            }
        }
        $cautionsDetenues = 0.0;
        $cautionsARestituer = [];
        foreach ($cautions as $caution) {
            if ($caution->getStatut() === Caution::STATUT_ENCAISSEE) {
                $cautionsDetenues += (float) $caution->getMontant();
                $cautionsARestituer[] = $this->serialiseur->cautionGestion($caution);
            }
        }
        $penalitesAttente = [];
        $penalitesAttenteTotal = 0.0;
        foreach ($penalites as $penalite) {
            if ($penalite->getStatut() !== Penalite::STATUT_PAYEE) {
                $penalitesAttenteTotal += (float) $penalite->getMontant();
                $penalitesAttente[] = $this->serialiseur->penaliteGestion($penalite);
            }
        }
        $vehiculesMaintenance = array_values(array_filter(
            $vehiculesGestion,
            static fn (array $v): bool => $v['etat_code'] === 'maintenance',
        ));
        $disponibles = count(array_filter($vehicules, static fn (Vehicule $v): bool => strtolower($v->getEtat()) === 'disponible'));
        $enAttenteReservations = count(array_filter(
            $reservations,
            static fn (Reservation $r): bool => $r->getStatut() === Reservation::STATUT_EN_ATTENTE,
        ));
        $employes = count(array_filter(
            $utilisateurs,
            static fn (Utilisateur $u): bool => $u->getRole() === Utilisateur::ROLE_EMPLOYE,
        ));
        $clients = count(array_filter(
            $utilisateurs,
            static fn (Utilisateur $u): bool => $u->getRole() === Utilisateur::ROLE_CLIENT,
        ));

        $kpis = [
            'revenus_annee' => round($revenusAnnee, 2),
            'locations_annee' => $locationsAnnee,
            'penalites_payees' => round($penalitesPayees, 2),
            'finance_totale' => round($revenusAnnee + $penalitesPayees, 2),
            'meilleur_mois' => $meilleurMois,
            'panier_moyen' => $locationsAnnee > 0 ? round($revenusAnnee / $locationsAnnee, 2) : 0.0,
            'disponibles' => $disponibles,
            'total_vehicules' => count($vehicules),
            'employes' => $employes,
            'clients' => $clients,
            'en_attente_reservations' => $enAttenteReservations,
            'cautions_detenues' => round($cautionsDetenues, 2),
            'penalites_attente_total' => round($penalitesAttenteTotal, 2),
            'nb_alertes' => count($cautionsARestituer) + count($penalitesAttente) + count($vehiculesMaintenance),
        ];

        return $this->json([
            'aujourd_hui' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'taux_penalite' => $taux,
            'parametres' => ['taux_penalite' => $taux],
            'finances' => $finances,
            'top_vehicules' => $this->serialiseur->topVehicules($vehicules, $reservations),
            'vehicules' => $vehiculesGestion,
            'utilisateurs' => array_map($this->serialiseur->utilisateurGestion(...), $utilisateurs),
            'categories' => array_map(
                fn (Categorie $c): array => $this->serialiseur->categorieGestion($c) + ['nb_vehicules' => $c->getVehicules()->count()],
                $categories,
            ),
            'marques' => array_map(
                fn (Marque $m): array => $this->serialiseur->marqueGestion($m) + ['nb_vehicules' => $m->getVehicules()->count()],
                $marques,
            ),
            'reservations' => $reservationsGestion,
            'cautions' => $cautionsGestion,
            'penalites' => $penalitesGestion,
            'alertes' => [
                'cautions_a_restituer' => $cautionsARestituer,
                'penalites_a_payer' => $penalitesAttente,
                'vehicules_maintenance' => $vehiculesMaintenance,
            ],
            'kpis' => $kpis,
        ]);
    }

    /* ============================================================
       Véhicules
       ============================================================ */

    #[Route('/vehicules', name: 'vehicules_list', methods: ['GET'])]
    public function vehiculesList(): JsonResponse
    {
        return $this->json($this->listeVehiculesGestion());
    }

    #[Route('/vehicules', name: 'vehicules_creer', methods: ['POST'])]
    public function vehiculeCreer(Request $request): JsonResponse
    {
        return $this->enregistrerVehicule(null, $request);
    }

    #[Route('/vehicules/{id}', name: 'vehicules_show', methods: ['GET'])]
    public function vehiculeShow(string $id): JsonResponse
    {
        $vehicule = $this->vehiculeRepository->findOneWithRelations($id);
        if (!$vehicule instanceof Vehicule) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $compteurs = $this->compterLocationsParVehicule($this->reservationRepository->findAllWithRelations());

        return $this->json($this->serialiseur->vehiculeGestion($vehicule, $compteurs[$id] ?? 0));
    }

    #[Route('/vehicules/{id}', name: 'vehicules_modifier', methods: ['PATCH', 'PUT'])]
    public function vehiculeModifier(string $id, Request $request): JsonResponse
    {
        $vehicule = $this->vehiculeRepository->findOneWithRelations($id);
        if (!$vehicule instanceof Vehicule) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->enregistrerVehicule($vehicule, $request);
    }

    #[Route('/vehicules/{id}', name: 'vehicules_supprimer', methods: ['DELETE'])]
    public function vehiculeSupprimer(string $id): JsonResponse
    {
        $vehicule = $this->vehiculeRepository->findOneWithRelations($id);
        if (!$vehicule instanceof Vehicule) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($this->reservationRepository->countForVehicule($vehicule) > 0) {
            return $this->json(
                ['error' => 'Impossible de supprimer ce véhicule : des réservations y sont rattachées.'],
                Response::HTTP_CONFLICT,
            );
        }

        $this->entityManager->remove($vehicule);
        $this->entityManager->flush();

        return $this->json(['message' => 'Véhicule supprimé.']);
    }

    private function enregistrerVehicule(?Vehicule $vehicule, Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $creation = $vehicule === null;
        $vehicule ??= new Vehicule();

        try {
            $this->appliquerDonneesVehicule($vehicule, $data, $creation);
            if ($creation) {
                $this->entityManager->persist($vehicule);
            }
            $this->entityManager->flush();
            $this->entityManager->refresh($vehicule);
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(
                    ['error' => 'Cette matricule est déjà utilisée par un autre véhicule.'],
                    Response::HTTP_CONFLICT,
                );
            }
            throw $exception;
        }

        $compteurs = $this->compterLocationsParVehicule($this->reservationRepository->findAllWithRelations());
        $id = $vehicule->getId()?->toRfc4122() ?? '';

        return $this->json(
            [
                'message' => $creation ? 'Véhicule ajouté à la flotte.' : 'Véhicule mis à jour.',
                'vehicule' => $this->serialiseur->vehiculeGestion($vehicule, $compteurs[$id] ?? 0),
            ],
            $creation ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function appliquerDonneesVehicule(Vehicule $vehicule, array $data, bool $creation): void
    {
        if ($creation || array_key_exists('modele', $data)) {
            $modele = trim((string) ($data['modele'] ?? ''));
            if ($modele === '') {
                throw new ApiException('Le modèle est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (mb_strlen($modele) > 100) {
                throw new ApiException('Le modèle ne doit pas dépasser 100 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setModele($modele);
        }

        if ($creation || array_key_exists('matricule', $data) || array_key_exists('plaque', $data)) {
            $matricule = mb_strtoupper(trim((string) ($data['matricule'] ?? $data['plaque'] ?? '')));
            if ($matricule === '') {
                throw new ApiException('La matricule est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (mb_strlen($matricule) > 30) {
                throw new ApiException('La matricule ne doit pas dépasser 30 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $id = $vehicule->getId()?->toRfc4122();
            if ($this->vehiculeRepository->matriculeDejaUtilisee($matricule, $id)) {
                throw new ApiException('Cette matricule est déjà utilisée par un autre véhicule.', Response::HTTP_CONFLICT);
            }
            $vehicule->setMatricule($matricule);
        }

        if ($creation || array_key_exists('prix_jour', $data)) {
            if (!is_numeric($data['prix_jour'] ?? null) || (float) $data['prix_jour'] <= 0) {
                throw new ApiException('Le prix journalier doit être supérieur à 0.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setPrixJour(number_format((float) $data['prix_jour'], 2, '.', ''));
        }

        if ($creation || array_key_exists('etat', $data) || array_key_exists('etat_code', $data)) {
            $etatBrut = $data['etat_code'] ?? $data['etat'] ?? 'disponible';
            $etat = Normalisation::etatVehicule(is_string($etatBrut) ? $etatBrut : null);
            if ($etat === null) {
                throw new ApiException('État de véhicule invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setEtat($etat);
        }

        if ($creation || array_key_exists('kilometrage', $data) || array_key_exists('km', $data)) {
            $kmBrut = $data['kilometrage'] ?? $data['km'] ?? 0;
            if (!is_numeric($kmBrut) || (int) $kmBrut < 0) {
                throw new ApiException('Le kilométrage doit être un entier positif.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setKilometrage((int) $kmBrut);
        }

        $marqueFournie = array_key_exists('marque_id', $data) || array_key_exists('marque', $data);
        if ($marqueFournie) {
            $marqueId = trim((string) ($data['marque_id'] ?? ''));
            $marqueNom = trim((string) ($data['marque'] ?? ''));
            $marque = null;
            if ($marqueId !== '' && Uuid::isValid($marqueId)) {
                $marque = $this->marqueRepository->find($marqueId);
            } elseif ($marqueNom !== '') {
                $marque = $this->trouverMarqueParNom($marqueNom);
            }
            if (!$marque instanceof Marque) {
                throw new ApiException('Marque inconnue.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setMarque($marque);
        }

        $categorieFournie = array_key_exists('categorie_id', $data) || array_key_exists('categorie', $data);
        $categorie = null;
        if ($categorieFournie) {
            $categorieId = trim((string) ($data['categorie_id'] ?? ''));
            $categorieNom = trim((string) ($data['categorie'] ?? ''));
            if ($categorieId !== '' && Uuid::isValid($categorieId)) {
                $categorie = $this->categorieRepository->find($categorieId);
            } elseif ($categorieNom !== '') {
                $categorie = $this->trouverCategorieParNom($categorieNom);
            }
            if (!$categorie instanceof Categorie) {
                throw new ApiException('Catégorie inconnue.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setCategorie($categorie);
        }

        if (array_key_exists('caution', $data)) {
            if (!is_numeric($data['caution']) || (float) $data['caution'] < 0) {
                throw new ApiException('La caution doit être un montant positif.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setCaution(number_format((float) $data['caution'], 2, '.', ''));
        } elseif ($creation && $categorie instanceof Categorie) {
            $vehicule->setCaution($categorie->getCaution());
        }

        if ($creation || array_key_exists('type_carburant', $data) || array_key_exists('type_carburant_code', $data)) {
            $brut = $data['type_carburant_code'] ?? $data['type_carburant'] ?? 'diesel';
            $code = Normalisation::carburant(is_string($brut) ? $brut : null);
            if ($code === null) {
                throw new ApiException('Type de carburant invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $ref = $this->typeCarburantRepository->findOneBy(['code' => $code]);
            if (!$ref instanceof TypeCarburant) {
                $ref = (new TypeCarburant())->setCode($code)->setLibelle($this->libelleCarburant($code));
                $this->entityManager->persist($ref);
            }
            $vehicule->setTypeCarburant($code)->setTypeCarburantRef($ref);
        }

        if ($creation || array_key_exists('boite_vitesse', $data) || array_key_exists('boite_vitesse_code', $data)) {
            $brut = $data['boite_vitesse_code'] ?? $data['boite_vitesse'] ?? 'manuel';
            $code = Normalisation::boite(is_string($brut) ? $brut : null);
            if ($code === null) {
                throw new ApiException('Boîte de vitesse invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $ref = $this->boiteVitesseRepository->findOneBy(['code' => $code]);
            if (!$ref instanceof BoiteVitesse) {
                $ref = (new BoiteVitesse())->setCode($code)->setLibelle($code === 'auto' ? 'Automatique' : 'Manuelle');
                $this->entityManager->persist($ref);
            }
            $vehicule->setBoiteVitesse($code)->setBoiteVitesseRef($ref);
        }

        if (array_key_exists('type_voiture', $data)) {
            $typeVoiture = trim((string) ($data['type_voiture'] ?? ''));
            $vehicule->setTypeVoiture($typeVoiture !== '' ? $typeVoiture : null);
        }
        if (array_key_exists('image_url', $data)) {
            $image = trim((string) ($data['image_url'] ?? ''));
            $vehicule->setImageUrl($image !== '' ? $image : null);
        }
        if (array_key_exists('description', $data)) {
            $description = trim((string) ($data['description'] ?? ''));
            $vehicule->setDescription($description !== '' ? $description : null);
        }

        if (array_key_exists('prochaine_vidange', $data) || array_key_exists('vidange', $data)) {
            $vidange = $data['prochaine_vidange'] ?? $data['vidange'];
            if ($vidange !== null && (!is_numeric($vidange) || (int) $vidange < 0)) {
                throw new ApiException('La prochaine vidange doit être un entier positif.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $vehicule->setProchaineVidange($vidange !== null ? (int) $vidange : null);
        } elseif ($creation || $vehicule->getProchaineVidange() === null) {
            $vehicule->setProchaineVidange($vehicule->getKilometrage() + 10000);
        }

        if ($creation) {
            $vehicule->setCreatedAt(new \DateTimeImmutable());
            $vehicule->setBesoinsTechniques([]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listeVehiculesGestion(): array
    {
        $vehicules = $this->vehiculeRepository->findAllWithRelations();
        $compteurs = $this->compterLocationsParVehicule($this->reservationRepository->findAllWithRelations());

        return array_map(
            fn (Vehicule $v): array => $this->serialiseur->vehiculeGestion($v, $compteurs[$v->getId()?->toRfc4122() ?? ''] ?? 0),
            $vehicules,
        );
    }

    /**
     * @param list<Reservation> $reservations
     *
     * @return array<string, int>
     */
    private function compterLocationsParVehicule(array $reservations): array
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

        return $compteurs;
    }

    /* ============================================================
       Utilisateurs (employés / administrateurs)
       ============================================================ */

    #[Route('/utilisateurs', name: 'utilisateurs_list', methods: ['GET'])]
    public function utilisateursList(Request $request): JsonResponse
    {
        $roleBrut = trim((string) $request->query->get('role', ''));
        if ($roleBrut !== '') {
            $role = Normalisation::role($roleBrut);
            if ($role === null) {
                return $this->json(['error' => 'Rôle invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $utilisateurs = $this->utilisateurRepository->findByRole($role);
        } else {
            $utilisateurs = $this->utilisateurRepository->findAllOrdered();
        }

        return $this->json(array_map($this->serialiseur->utilisateurGestion(...), $utilisateurs));
    }

    #[Route('/utilisateurs', name: 'utilisateurs_creer', methods: ['POST'])]
    public function utilisateurCreer(Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $utilisateur = new Utilisateur();
            $this->appliquerDonneesUtilisateur($utilisateur, $data, true);
            $this->entityManager->persist($utilisateur);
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
            [
                'message' => 'Compte créé.',
                'utilisateur' => $this->serialiseur->utilisateurGestion($utilisateur),
            ],
            Response::HTTP_CREATED,
        );
    }

    #[Route('/utilisateurs/{id}', name: 'utilisateurs_modifier', methods: ['PATCH', 'PUT'])]
    public function utilisateurModifier(string $id, Request $request): JsonResponse
    {
        $utilisateur = $this->trouverUtilisateur($id);
        if (!$utilisateur instanceof Utilisateur) {
            return $this->json(['error' => 'Compte introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->appliquerDonneesUtilisateur($utilisateur, $data, false);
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
            'message' => 'Compte mis à jour.',
            'utilisateur' => $this->serialiseur->utilisateurGestion($utilisateur),
        ]);
    }

    #[Route('/utilisateurs/{id}/basculer', name: 'utilisateurs_basculer', methods: ['POST', 'PATCH'])]
    public function utilisateurBasculer(string $id): JsonResponse
    {
        $utilisateur = $this->trouverUtilisateur($id);
        if (!$utilisateur instanceof Utilisateur) {
            return $this->json(['error' => 'Compte introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $nouvelEtat = !$utilisateur->isActif();
        if (
            $utilisateur->getRole() === Utilisateur::ROLE_ADMINISTRATEUR
            && !$nouvelEtat
            && $this->utilisateurRepository->countActifsParRole(Utilisateur::ROLE_ADMINISTRATEUR) <= 1
        ) {
            return $this->json(
                ['error' => 'Impossible de désactiver le dernier administrateur actif.'],
                Response::HTTP_CONFLICT,
            );
        }

        $utilisateur->setActif($nouvelEtat);
        $this->entityManager->flush();

        return $this->json([
            'message' => $nouvelEtat ? 'Compte réactivé.' : 'Compte désactivé.',
            'utilisateur' => $this->serialiseur->utilisateurGestion($utilisateur),
        ]);
    }

    #[Route('/utilisateurs/{id}', name: 'utilisateurs_supprimer', methods: ['DELETE'])]
    public function utilisateurSupprimer(string $id): JsonResponse
    {
        $utilisateur = $this->trouverUtilisateur($id);
        if (!$utilisateur instanceof Utilisateur) {
            return $this->json(['error' => 'Compte introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if (
            $utilisateur->getRole() === Utilisateur::ROLE_ADMINISTRATEUR
            && $this->utilisateurRepository->countParRole(Utilisateur::ROLE_ADMINISTRATEUR) <= 1
        ) {
            return $this->json(
                ['error' => 'Impossible de supprimer le dernier administrateur.'],
                Response::HTTP_CONFLICT,
            );
        }
        if ($this->reservationRepository->countForUtilisateur($utilisateur) > 0) {
            return $this->json(
                ['error' => 'Impossible de supprimer ce compte : des réservations y sont rattachées.'],
                Response::HTTP_CONFLICT,
            );
        }

        try {
            $this->entityManager->remove($utilisateur);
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

        return $this->json(['message' => 'Compte supprimé.']);
    }

    private function trouverUtilisateur(string $id): ?Utilisateur
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->utilisateurRepository->find($id);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function appliquerDonneesUtilisateur(Utilisateur $utilisateur, array $data, bool $creation): void
    {
        if ($creation || array_key_exists('nom', $data)) {
            $nom = trim((string) ($data['nom'] ?? ''));
            if (mb_strlen($nom) < 2) {
                throw new ApiException('Le nom complet est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (mb_strlen($nom) > 100) {
                throw new ApiException('Le nom complet ne doit pas dépasser 100 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $utilisateur->setNom($nom);
        }

        if ($creation || array_key_exists('email', $data)) {
            $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
            if (!filter_var($email, \FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
                throw new ApiException('Saisissez une adresse e-mail valide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $id = $utilisateur->getId()?->toRfc4122();
            if ($this->utilisateurRepository->emailDejaUtilise($email, $id)) {
                throw new ApiException('Un compte utilise déjà cette adresse e-mail.', Response::HTTP_CONFLICT);
            }
            $utilisateur->setEmail($email);
        }

        if (array_key_exists('tel', $data) || array_key_exists('telephone', $data)) {
            $tel = trim((string) ($data['tel'] ?? $data['telephone'] ?? ''));
            if (mb_strlen($tel) > 20) {
                throw new ApiException('Le numéro de téléphone ne doit pas dépasser 20 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $utilisateur->setTelephone($tel !== '' ? $tel : null);
        }

        $ancienRole = $utilisateur->getRole();
        $ancienActif = $utilisateur->isActif();

        if ($creation || array_key_exists('role', $data) || array_key_exists('role_code', $data)) {
            $roleBrut = $data['role_code'] ?? $data['role'] ?? Utilisateur::ROLE_EMPLOYE;
            $role = Normalisation::role(is_string($roleBrut) ? $roleBrut : null);
            if ($role === null) {
                throw new ApiException('Rôle invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $utilisateur->setRole($role);
        }

        if (array_key_exists('actif', $data)) {
            $utilisateur->setActif((bool) $data['actif']);
        } elseif (array_key_exists('statut', $data)) {
            $statut = Normalisation::sansAccents((string) $data['statut']);
            $utilisateur->setActif(!in_array($statut, ['inactif', 'inactive', 'desactive', 'desactivee', 'false', '0'], true) || $statut === '');
        } elseif ($creation) {
            $utilisateur->setActif(true);
        }

        if (
            !$creation
            && $ancienRole === Utilisateur::ROLE_ADMINISTRATEUR
            && $ancienActif
            && ($utilisateur->getRole() !== Utilisateur::ROLE_ADMINISTRATEUR || !$utilisateur->isActif())
            && $this->utilisateurRepository->countActifsParRole(Utilisateur::ROLE_ADMINISTRATEUR) <= 1
        ) {
            throw new ApiException('Impossible de désactiver le dernier administrateur actif.', Response::HTTP_CONFLICT);
        }

        $motDePasse = $data['mdp'] ?? $data['password'] ?? null;
        if ($creation) {
            if (!is_string($motDePasse) || strlen($motDePasse) < 8) {
                throw new ApiException('Le mot de passe doit contenir au moins 8 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (strlen($motDePasse) > 4096) {
                throw new ApiException('Le mot de passe est trop long.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $utilisateur->setMotDePasseHash($this->passwordHasher->hashPassword($utilisateur, $motDePasse));
            $utilisateur->setCreatedAt(new \DateTimeImmutable());
        } elseif (is_string($motDePasse) && $motDePasse !== '') {
            if (strlen($motDePasse) < 8) {
                throw new ApiException('Le mot de passe doit contenir au moins 8 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (strlen($motDePasse) > 4096) {
                throw new ApiException('Le mot de passe est trop long.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $utilisateur->setMotDePasseHash($this->passwordHasher->hashPassword($utilisateur, $motDePasse));
        }
    }

    /* ============================================================
       Catégories et marques
       ============================================================ */

    #[Route('/categories', name: 'categories_list', methods: ['GET'])]
    public function categoriesList(): JsonResponse
    {
        $categories = $this->categorieRepository->findBy([], ['nom' => 'ASC']);

        return $this->json(array_map(
            fn (Categorie $c): array => $this->serialiseur->categorieGestion($c) + ['nb_vehicules' => $c->getVehicules()->count()],
            $categories,
        ));
    }

    #[Route('/categories', name: 'categories_creer', methods: ['POST'])]
    public function categorieCreer(Request $request): JsonResponse
    {
        return $this->enregistrerCategorie(null, $request);
    }

    #[Route('/categories/{id}', name: 'categories_modifier', methods: ['PATCH', 'PUT'])]
    public function categorieModifier(string $id, Request $request): JsonResponse
    {
        $categorie = Uuid::isValid($id) ? $this->categorieRepository->find($id) : null;
        if (!$categorie instanceof Categorie) {
            return $this->json(['error' => 'Catégorie introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->enregistrerCategorie($categorie, $request);
    }

    #[Route('/categories/{id}', name: 'categories_supprimer', methods: ['DELETE'])]
    public function categorieSupprimer(string $id): JsonResponse
    {
        $categorie = Uuid::isValid($id) ? $this->categorieRepository->find($id) : null;
        if (!$categorie instanceof Categorie) {
            return $this->json(['error' => 'Catégorie introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($this->categorieRepository->countVehicules($categorie) > 0 || $categorie->getVehicules()->count() > 0) {
            return $this->json(
                ['error' => sprintf('Impossible de supprimer « %s » : des véhicules l’utilisent encore.', $categorie->getNom())],
                Response::HTTP_CONFLICT,
            );
        }

        $this->entityManager->remove($categorie);
        $this->entityManager->flush();

        return $this->json(['message' => 'Catégorie supprimée.']);
    }

    private function enregistrerCategorie(?Categorie $categorie, Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $creation = $categorie === null;
        $categorie ??= new Categorie();

        try {
            if ($creation || array_key_exists('nom', $data)) {
                $nom = trim((string) ($data['nom'] ?? ''));
                if ($nom === '') {
                    throw new ApiException('Le nom de la catégorie est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if (mb_strlen($nom) > 100) {
                    throw new ApiException('Le nom ne doit pas dépasser 100 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if ($this->categorieRepository->nomDejaUtilise($nom, $categorie->getId()?->toRfc4122())) {
                    throw new ApiException('Ce nom de catégorie existe déjà.', Response::HTTP_CONFLICT);
                }
                $categorie->setNom($nom);
            }
            if ($creation || array_key_exists('description', $data)) {
                $description = trim((string) ($data['description'] ?? ''));
                $categorie->setDescription($description !== '' ? $description : null);
            }
            if ($creation || array_key_exists('caution', $data)) {
                $cautionBrute = $data['caution'] ?? 3000;
                if (!is_numeric($cautionBrute) || (float) $cautionBrute < 0) {
                    throw new ApiException('La caution doit être un montant positif.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $categorie->setCaution(number_format((float) $cautionBrute, 2, '.', ''));
            }
            if ($creation) {
                $this->entityManager->persist($categorie);
            }
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Ce nom de catégorie existe déjà.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            [
                'message' => $creation ? 'Catégorie ajoutée.' : 'Catégorie mise à jour.',
                'categorie' => $this->serialiseur->categorieGestion($categorie) + ['nb_vehicules' => $categorie->getVehicules()->count()],
            ],
            $creation ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    #[Route('/marques', name: 'marques_list', methods: ['GET'])]
    public function marquesList(): JsonResponse
    {
        $marques = $this->marqueRepository->findBy([], ['nom' => 'ASC']);

        return $this->json(array_map(
            fn (Marque $m): array => $this->serialiseur->marqueGestion($m) + ['nb_vehicules' => $m->getVehicules()->count()],
            $marques,
        ));
    }

    #[Route('/marques', name: 'marques_creer', methods: ['POST'])]
    public function marqueCreer(Request $request): JsonResponse
    {
        return $this->enregistrerMarque(null, $request);
    }

    #[Route('/marques/{id}', name: 'marques_modifier', methods: ['PATCH', 'PUT'])]
    public function marqueModifier(string $id, Request $request): JsonResponse
    {
        $marque = Uuid::isValid($id) ? $this->marqueRepository->find($id) : null;
        if (!$marque instanceof Marque) {
            return $this->json(['error' => 'Marque introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->enregistrerMarque($marque, $request);
    }

    #[Route('/marques/{id}', name: 'marques_supprimer', methods: ['DELETE'])]
    public function marqueSupprimer(string $id): JsonResponse
    {
        $marque = Uuid::isValid($id) ? $this->marqueRepository->find($id) : null;
        if (!$marque instanceof Marque) {
            return $this->json(['error' => 'Marque introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($this->marqueRepository->countVehicules($marque) > 0 || $marque->getVehicules()->count() > 0) {
            return $this->json(
                ['error' => sprintf('Impossible de supprimer « %s » : des véhicules l’utilisent encore.', $marque->getNom())],
                Response::HTTP_CONFLICT,
            );
        }

        $this->entityManager->remove($marque);
        $this->entityManager->flush();

        return $this->json(['message' => 'Marque supprimée.']);
    }

    private function enregistrerMarque(?Marque $marque, Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $creation = $marque === null;
        $marque ??= new Marque();

        try {
            if ($creation || array_key_exists('nom', $data)) {
                $nom = trim((string) ($data['nom'] ?? ''));
                if ($nom === '') {
                    throw new ApiException('Le nom de la marque est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if (mb_strlen($nom) > 100) {
                    throw new ApiException('Le nom ne doit pas dépasser 100 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if ($this->marqueRepository->nomDejaUtilise($nom, $marque->getId()?->toRfc4122())) {
                    throw new ApiException('Cette marque existe déjà.', Response::HTTP_CONFLICT);
                }
                $marque->setNom($nom);
            }
            if ($creation || array_key_exists('pays', $data)) {
                $pays = trim((string) ($data['pays'] ?? ''));
                $marque->setPays($pays);
            }
            if ($creation) {
                $this->entityManager->persist($marque);
            }
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Cette marque existe déjà.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            [
                'message' => $creation ? 'Marque ajoutée.' : 'Marque mise à jour.',
                'marque' => $this->serialiseur->marqueGestion($marque) + ['nb_vehicules' => $marque->getVehicules()->count()],
            ],
            $creation ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    /* ============================================================
       Cautions
       ============================================================ */

    #[Route('/cautions', name: 'cautions_list', methods: ['GET'])]
    public function cautionsList(): JsonResponse
    {
        return $this->json(array_map($this->serialiseur->cautionGestion(...), $this->cautionRepository->findAllAvecRelations()));
    }

    #[Route('/cautions', name: 'cautions_creer', methods: ['POST'])]
    public function cautionCreer(Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $reservation = $this->resoudreReservation($data);
            if ($reservation->getCaution() !== null) {
                throw new ApiException('Une caution existe déjà pour cette réservation.', Response::HTTP_CONFLICT);
            }

            $defaut = $this->gestionReservations->cautionParDefaut($reservation->getVehicule() ?? new Vehicule());
            $montantBrut = $data['montant'] ?? $defaut;
            if (!is_numeric($montantBrut) || (float) $montantBrut <= 0) {
                throw new ApiException('Le montant de la caution doit être supérieur à 0.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $statut = Caution::STATUT_ENCAISSEE;
            if (array_key_exists('statut', $data) || array_key_exists('statut_code', $data)) {
                $statut = Normalisation::statutCaution((string) ($data['statut_code'] ?? $data['statut']));
                if ($statut === null) {
                    throw new ApiException('Statut de caution invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }
            $date = isset($data['date']) && trim((string) $data['date']) !== ''
                ? Normalisation::date((string) $data['date'])
                : new \DateTimeImmutable();
            if ($date === null) {
                throw new ApiException('Date de caution invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $note = trim((string) ($data['note'] ?? ''));

            $caution = (new Caution())
                ->setReservation($reservation)
                ->setMontant(number_format((float) $montantBrut, 2, '.', ''))
                ->setStatut($statut)
                ->setNote($note !== '' ? $note : null)
                ->setCreatedAt($date->setTime((int) date('H'), (int) date('i'), (int) date('s')));

            $this->entityManager->persist($caution);
            $utilisateur = $reservation->getUtilisateur();
            if ($utilisateur instanceof Utilisateur) {
                $this->notifications->envoyer(
                    $utilisateur,
                    sprintf(
                        'Une caution de %s DH a été enregistrée pour la réservation %s.',
                        number_format((float) $montantBrut, 2, ',', ' '),
                        $reservation->getDossier(),
                    ),
                );
            }
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Une caution existe déjà pour cette réservation.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            ['message' => 'Caution enregistrée.', 'caution' => $this->serialiseur->cautionGestion($caution)],
            Response::HTTP_CREATED,
        );
    }

    #[Route('/cautions/{id}', name: 'cautions_modifier', methods: ['PATCH', 'PUT'])]
    public function cautionModifier(string $id, Request $request): JsonResponse
    {
        $caution = $this->cautionRepository->findOneAvecRelations($id);
        if (!$caution instanceof Caution) {
            return $this->json(['error' => 'Caution introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->appliquerModificationCaution($caution, $data);
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json(['message' => 'Caution mise à jour.', 'caution' => $this->serialiseur->cautionGestion($caution)]);
    }

    #[Route('/cautions/{id}/statut', name: 'cautions_statut', methods: ['POST', 'PATCH'])]
    public function cautionChangerStatut(string $id, Request $request): JsonResponse
    {
        $caution = $this->cautionRepository->findOneAvecRelations($id);
        if (!$caution instanceof Caution) {
            return $this->json(['error' => 'Caution introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null || !array_key_exists('statut', $data)) {
            return $this->json(['error' => 'Le statut est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->appliquerModificationCaution($caution, $data);
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json(['message' => 'Statut de la caution mis à jour.', 'caution' => $this->serialiseur->cautionGestion($caution)]);
    }

    #[Route('/cautions/{id}', name: 'cautions_supprimer', methods: ['DELETE'])]
    public function cautionSupprimer(string $id): JsonResponse
    {
        $caution = $this->cautionRepository->findOneAvecRelations($id);
        if (!$caution instanceof Caution) {
            return $this->json(['error' => 'Caution introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $this->entityManager->remove($caution);
        $this->entityManager->flush();

        return $this->json(['message' => 'Caution supprimée.']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function appliquerModificationCaution(Caution $caution, array $data): void
    {
        $ancienStatut = $caution->getStatut();

        if (array_key_exists('montant', $data)) {
            if (!is_numeric($data['montant']) || (float) $data['montant'] <= 0) {
                throw new ApiException('Le montant de la caution doit être supérieur à 0.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $caution->setMontant(number_format((float) $data['montant'], 2, '.', ''));
        }
        if (array_key_exists('statut', $data) || array_key_exists('statut_code', $data)) {
            $statut = Normalisation::statutCaution((string) ($data['statut_code'] ?? $data['statut']));
            if ($statut === null) {
                throw new ApiException('Statut de caution invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $caution->setStatut($statut);
        }
        if (array_key_exists('note', $data)) {
            $note = trim((string) ($data['note'] ?? ''));
            $caution->setNote($note !== '' ? $note : null);
        }
        if (array_key_exists('date', $data) && trim((string) $data['date']) !== '') {
            $date = Normalisation::date((string) $data['date']);
            if ($date === null) {
                throw new ApiException('Date de caution invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $caution->setCreatedAt($date->setTime((int) date('H'), (int) date('i'), (int) date('s')));
        }

        if ($caution->getStatut() !== $ancienStatut) {
            $utilisateur = $caution->getReservation()?->getUtilisateur();
            if ($utilisateur instanceof Utilisateur) {
                $this->notifications->envoyer(
                    $utilisateur,
                    sprintf(
                        'Le statut de votre caution (%s DH) est maintenant : %s.',
                        number_format((float) $caution->getMontant(), 2, ',', ' '),
                        Normalisation::statutCautionLabel($caution->getStatut()),
                    ),
                );
            }
        }
    }

    /* ============================================================
       Pénalités et paramètres
       ============================================================ */

    #[Route('/penalites', name: 'penalites_list', methods: ['GET'])]
    public function penalitesList(): JsonResponse
    {
        return $this->json(array_map($this->serialiseur->penaliteGestion(...), $this->penaliteRepository->findAllAvecRelations()));
    }

    #[Route('/penalites', name: 'penalites_creer', methods: ['POST'])]
    public function penaliteCreer(Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $reservation = $this->resoudreReservation($data);
            if ($reservation->getPenalite() !== null) {
                throw new ApiException('Une pénalité existe déjà pour cette réservation.', Response::HTTP_CONFLICT);
            }

            $joursBruts = $data['joursRetard'] ?? $data['jours_retard'] ?? null;
            if (!is_numeric($joursBruts) || (int) $joursBruts <= 0) {
                throw new ApiException('Le nombre de jours de retard doit être supérieur à 0.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $jours = (int) $joursBruts;

            $tauxBrut = $data['taux'] ?? $this->serialiseur->tauxPenalite();
            if (!is_numeric($tauxBrut) || (float) $tauxBrut < 0) {
                throw new ApiException('Le taux de pénalité doit être un nombre positif.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $taux = (float) $tauxBrut;

            $statut = Penalite::STATUT_A_PAYER;
            if (array_key_exists('statut', $data) || array_key_exists('statut_code', $data)) {
                $statut = Normalisation::statutPenalite((string) ($data['statut_code'] ?? $data['statut']));
                if ($statut === null) {
                    throw new ApiException('Statut de pénalité invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }
            $date = isset($data['date']) && trim((string) $data['date']) !== ''
                ? Normalisation::date((string) $data['date'])
                : new \DateTimeImmutable();
            if ($date === null) {
                throw new ApiException('Date de pénalité invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $note = trim((string) ($data['note'] ?? ''));

            $penalite = (new Penalite())
                ->setReservation($reservation)
                ->setJoursRetard($jours)
                ->setTaux(number_format($taux, 2, '.', ''))
                ->setMontant($this->penalites->calculerMontant($jours, $reservation->getPrixJour(), $taux))
                ->setStatut($statut)
                ->setNote($note !== '' ? $note : null)
                ->setCreatedAt($date->setTime((int) date('H'), (int) date('i'), (int) date('s')));

            $this->entityManager->persist($penalite);
            $utilisateur = $reservation->getUtilisateur();
            if ($utilisateur instanceof Utilisateur) {
                $this->notifications->envoyer(
                    $utilisateur,
                    sprintf(
                        'Une pénalité de %s DH a été enregistrée pour la réservation %s (%d jour(s) de retard).',
                        number_format((float) $penalite->getMontant(), 2, ',', ' '),
                        $reservation->getDossier(),
                        $jours,
                    ),
                );
            }
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Une pénalité existe déjà pour cette réservation.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            ['message' => 'Pénalité enregistrée.', 'penalite' => $this->serialiseur->penaliteGestion($penalite)],
            Response::HTTP_CREATED,
        );
    }

    #[Route('/penalites/{id}', name: 'penalites_modifier', methods: ['PATCH', 'PUT'])]
    public function penaliteModifier(string $id, Request $request): JsonResponse
    {
        $penalite = $this->penaliteRepository->findOneAvecRelations($id);
        if (!$penalite instanceof Penalite) {
            return $this->json(['error' => 'Pénalité introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->appliquerModificationPenalite($penalite, $data);
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json(['message' => 'Pénalité mise à jour.', 'penalite' => $this->serialiseur->penaliteGestion($penalite)]);
    }

    #[Route('/penalites/{id}/statut', name: 'penalites_statut', methods: ['POST', 'PATCH'])]
    public function penaliteChangerStatut(string $id, Request $request): JsonResponse
    {
        $penalite = $this->penaliteRepository->findOneAvecRelations($id);
        if (!$penalite instanceof Penalite) {
            return $this->json(['error' => 'Pénalité introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null || !array_key_exists('statut', $data)) {
            return $this->json(['error' => 'Le statut est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->appliquerModificationPenalite($penalite, $data);
            $this->entityManager->flush();
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json(['message' => 'Statut de la pénalité mis à jour.', 'penalite' => $this->serialiseur->penaliteGestion($penalite)]);
    }

    #[Route('/penalites/{id}', name: 'penalites_supprimer', methods: ['DELETE'])]
    public function penaliteSupprimer(string $id): JsonResponse
    {
        $penalite = $this->penaliteRepository->findOneAvecRelations($id);
        if (!$penalite instanceof Penalite) {
            return $this->json(['error' => 'Pénalité introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $this->entityManager->remove($penalite);
        $this->entityManager->flush();

        return $this->json(['message' => 'Pénalité supprimée.']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function appliquerModificationPenalite(Penalite $penalite, array $data): void
    {
        $ancienStatut = $penalite->getStatut();
        $recalcul = false;

        if (array_key_exists('joursRetard', $data) || array_key_exists('jours_retard', $data)) {
            $joursBruts = $data['joursRetard'] ?? $data['jours_retard'];
            if (!is_numeric($joursBruts) || (int) $joursBruts <= 0) {
                throw new ApiException('Le nombre de jours de retard doit être supérieur à 0.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $penalite->setJoursRetard((int) $joursBruts);
            $recalcul = true;
        }
        if (array_key_exists('taux', $data)) {
            if (!is_numeric($data['taux']) || (float) $data['taux'] < 0) {
                throw new ApiException('Le taux de pénalité doit être un nombre positif.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $penalite->setTaux(number_format((float) $data['taux'], 2, '.', ''));
            $recalcul = true;
        }
        if ($recalcul) {
            $reservation = $penalite->getReservation();
            $prixJour = $reservation?->getPrixJour() ?? '0.00';
            $penalite->setMontant($this->penalites->calculerMontant(
                $penalite->getJoursRetard(),
                $prixJour,
                (float) $penalite->getTaux(),
            ));
        }
        if (array_key_exists('statut', $data) || array_key_exists('statut_code', $data)) {
            $statut = Normalisation::statutPenalite((string) ($data['statut_code'] ?? $data['statut']));
            if ($statut === null) {
                throw new ApiException('Statut de pénalité invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $penalite->setStatut($statut);
        }
        if (array_key_exists('note', $data)) {
            $note = trim((string) ($data['note'] ?? ''));
            $penalite->setNote($note !== '' ? $note : null);
        }
        if (array_key_exists('date', $data) && trim((string) $data['date']) !== '') {
            $date = Normalisation::date((string) $data['date']);
            if ($date === null) {
                throw new ApiException('Date de pénalité invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $penalite->setCreatedAt($date->setTime((int) date('H'), (int) date('i'), (int) date('s')));
        }

        if ($penalite->getStatut() !== $ancienStatut) {
            $utilisateur = $penalite->getReservation()?->getUtilisateur();
            if ($utilisateur instanceof Utilisateur) {
                $this->notifications->envoyer(
                    $utilisateur,
                    sprintf(
                        'Le statut de votre pénalité de %s DH est maintenant : %s.',
                        number_format((float) $penalite->getMontant(), 2, ',', ' '),
                        Normalisation::statutPenaliteLabel($penalite->getStatut()),
                    ),
                );
            }
        }
    }

    #[Route('/parametres', name: 'parametres_show', methods: ['GET'])]
    public function parametresShow(): JsonResponse
    {
        return $this->json(['taux_penalite' => $this->serialiseur->tauxPenalite()]);
    }

    #[Route('/parametres', name: 'parametres_modifier', methods: ['PATCH', 'PUT', 'POST'])]
    public function parametresModifier(Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $tauxBrut = $data['taux_penalite'] ?? $data['taux'] ?? null;
        if (!is_numeric($tauxBrut) || (float) $tauxBrut < 0 || (float) $tauxBrut > 1000) {
            return $this->json(
                ['error' => 'Le taux de pénalité doit être un nombre positif.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $parametre = $this->parametreRepository->find(Parametre::SINGLETON_ID);
        if (!$parametre instanceof Parametre) {
            $parametre = (new Parametre())->setId(Parametre::SINGLETON_ID);
            $this->entityManager->persist($parametre);
        }
        $parametre->setTauxPenalite(number_format((float) $tauxBrut, 2, '.', ''));
        $this->entityManager->flush();

        return $this->json([
            'message' => sprintf('Taux de pénalité fixé à %s.', rtrim(rtrim(number_format((float) $tauxBrut, 2, '.', ''), '0'), '.')),
            'parametres' => ['taux_penalite' => (float) $parametre->getTauxPenalite()],
            'taux_penalite' => (float) $parametre->getTauxPenalite(),
        ]);
    }

    #[Route('/parametres/taux', name: 'parametres_taux', methods: ['POST', 'PATCH', 'PUT'])]
    public function parametresTaux(Request $request): JsonResponse
    {
        return $this->parametresModifier($request);
    }

    /* ============================================================
       Réservations
       ============================================================ */

    #[Route('/reservations', name: 'reservations_list', methods: ['GET'])]
    public function reservationsList(): JsonResponse
    {
        return $this->json(array_map(
            $this->serialiseur->reservationGestion(...),
            $this->reservationRepository->findAllWithRelations(),
        ));
    }

    #[Route('/reservations', name: 'reservations_creer', methods: ['POST'])]
    public function reservationCreer(Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $vehiculeId = trim((string) ($data['vehicule_id'] ?? $data['vehiculeId'] ?? ''));
            if (!Uuid::isValid($vehiculeId)) {
                throw new ApiException('Véhicule invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $debut = Normalisation::date((string) ($data['date_debut'] ?? $data['debut'] ?? ''));
            $fin = Normalisation::date((string) ($data['date_fin_prevue'] ?? $data['fin'] ?? ''));
            $erreurs = [];
            if ($debut === null) {
                $erreurs['date_debut'] = 'La date de début doit être au format YYYY-MM-DD.';
            }
            if ($fin === null) {
                $erreurs['date_fin_prevue'] = 'La date de fin doit être au format YYYY-MM-DD.';
            }
            if ($debut !== null && $fin !== null && $fin <= $debut) {
                $erreurs['date_fin_prevue'] = 'La date de fin doit être postérieure à la date de début.';
            }
            if ($erreurs !== []) {
                throw new ApiException('Données invalides : ' . implode(' ', $erreurs), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            /** @var \DateTimeImmutable $debut */
            /** @var \DateTimeImmutable $fin */

            $statutBrut = $data['statut'] ?? $data['statut_initial'] ?? 'en_attente';
            $statut = Normalisation::statutReservation(is_string($statutBrut) ? $statutBrut : null);
            if ($statut === null) {
                throw new ApiException('Statut de réservation invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $options = Normalisation::listeTextes($data['options'] ?? []);
            $lieu = trim((string) ($data['lieu'] ?? ''));

            $reservation = $this->entityManager->wrapInTransaction(function () use ($data, $vehiculeId, $debut, $fin, $statut, $options, $lieu): Reservation {
                $utilisateur = $this->resoudreOuCreerClientAdmin($data);
                $vehicule = $this->vehiculeRepository->verrouiller($vehiculeId);
                if (!$vehicule instanceof Vehicule) {
                    throw new ApiException('Véhicule introuvable.', Response::HTTP_NOT_FOUND);
                }

                $statutsActifs = [
                    Reservation::STATUT_EN_ATTENTE,
                    Reservation::STATUT_CONFIRMEE,
                    Reservation::STATUT_EN_COURS,
                ];
                if (in_array($statut, $statutsActifs, true)) {
                    if (strtolower($vehicule->getEtat()) === 'maintenance') {
                        throw new ApiException('Ce véhicule est en maintenance et ne peut pas être réservé.', Response::HTTP_CONFLICT);
                    }
                    if ($this->reservationRepository->existeChevauchement($vehicule, $debut, $fin)) {
                        throw new ApiException('Ce véhicule est déjà réservé sur cette période.', Response::HTTP_CONFLICT);
                    }
                }

                $reservation = (new Reservation())
                    ->setUtilisateur($utilisateur)
                    ->setVehicule($vehicule)
                    ->setDateDebut($debut)
                    ->setDateFinPrevue($fin)
                    ->setStatut($statut)
                    ->setPrixJour($vehicule->getPrixJour())
                    ->setOptions($options)
                    ->setLieu($lieu !== '' ? $lieu : null)
                    ->setCreatedAt(new \DateTimeImmutable());

                $this->entityManager->persist($reservation);

                if ($statut === Reservation::STATUT_EN_COURS) {
                    $vehicule->setEtat('loue');
                    if ($reservation->getDepartKm() === null) {
                        $reservation->setDepartKm($vehicule->getKilometrage());
                    }
                    $this->gestionReservations->creerCaution($reservation, Caution::STATUT_ENCAISSEE);
                }

                $this->notifications->envoyer(
                    $utilisateur,
                    sprintf(
                        'Une réservation pour %s du %s au %s a été créée (%s).',
                        $vehicule->getModele(),
                        $debut->format('d/m/Y'),
                        $fin->format('d/m/Y'),
                        Normalisation::statutReservationLabel($statut),
                    ),
                );
                $this->entityManager->flush();
                $this->entityManager->refresh($reservation);

                return $reservation;
            });
        } catch (ApiException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        } catch (DbalException $exception) {
            if ($this->estViolationContrainte($exception)) {
                return $this->json(['error' => 'Ce véhicule est déjà réservé sur cette période.'], Response::HTTP_CONFLICT);
            }
            throw $exception;
        }

        return $this->json(
            ['message' => 'Réservation créée.', 'reservation' => $this->serialiseur->reservationGestion($reservation)],
            Response::HTTP_CREATED,
        );
    }

    #[Route('/reservations/{id}/statut', name: 'reservations_statut', methods: ['PATCH', 'POST', 'PUT'])]
    public function reservationChangerStatut(string $id, Request $request): JsonResponse
    {
        return $this->changerStatutReservation($id, $request);
    }

    #[Route('/reservations/{id}', name: 'reservations_modifier', methods: ['PATCH', 'PUT'])]
    public function reservationModifier(string $id, Request $request): JsonResponse
    {
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        if (!array_key_exists('statut', $data) && !array_key_exists('statut_code', $data)) {
            return $this->json(['error' => 'Le statut est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->changerStatutReservation($id, $request);
    }

    private function changerStatutReservation(string $id, Request $request): JsonResponse
    {
        $reservation = $this->reservationRepository->findOneWithRelations($id);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $data = $this->lireJson($request);
        if ($data === null) {
            return $this->json(['error' => 'Corps de requête JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $statutBrut = $data['statut_code'] ?? $data['statut'] ?? null;
        $statut = Normalisation::statutReservation(is_string($statutBrut) ? $statutBrut : null);
        if ($statut === null) {
            return $this->json(['error' => 'Statut de réservation invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $motif = isset($data['motif']) ? (string) $data['motif'] : (isset($data['motif_refus']) ? (string) $data['motif_refus'] : null);

        try {
            $this->gestionReservations->changerStatut($reservation, $statut, $motif);
        } catch (\App\Exception\ReservationException $exception) {
            return $this->json(['error' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Statut de la réservation mis à jour.',
            'reservation' => $this->serialiseur->reservationGestion($reservation),
        ]);
    }

    #[Route('/reservations/{id}', name: 'reservations_supprimer', methods: ['DELETE'])]
    public function reservationSupprimer(string $id): JsonResponse
    {
        $reservation = $this->reservationRepository->findOneWithRelations($id);
        if (!$reservation instanceof Reservation) {
            return $this->json(['error' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $vehicule = $reservation->getVehicule();
        if (
            $vehicule instanceof Vehicule
            && $reservation->getStatut() === Reservation::STATUT_EN_COURS
            && strtolower($vehicule->getEtat()) === 'loue'
        ) {
            $vehicule->setEtat('disponible');
        }

        $this->entityManager->remove($reservation);
        $this->entityManager->flush();

        return $this->json(['message' => 'Réservation supprimée.']);
    }

    /* ============================================================
       Aides internes
       ============================================================ */

    /**
     * @param array<string, mixed> $data
     */
    private function resoudreReservation(array $data): Reservation
    {
        $id = trim((string) ($data['reservation_id'] ?? $data['reservationId'] ?? ''));
        if ($id !== '') {
            $reservation = $this->reservationRepository->findOneWithRelations($id);
            if (!$reservation instanceof Reservation) {
                throw new ApiException('Réservation introuvable.', Response::HTTP_NOT_FOUND);
            }

            return $reservation;
        }
        $dossier = trim((string) ($data['dossier'] ?? ''));
        if ($dossier !== '') {
            $reservation = $this->reservationRepository->findOneByDossier($dossier);
            if (!$reservation instanceof Reservation) {
                throw new ApiException(sprintf('Aucune réservation trouvée pour le dossier « %s ».', $dossier), Response::HTTP_NOT_FOUND);
            }

            return $reservation;
        }

        throw new ApiException('La réservation (reservation_id ou dossier) est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resoudreOuCreerClientAdmin(array $data): Utilisateur
    {
        $clientId = trim((string) ($data['client_id'] ?? $data['utilisateur_id'] ?? ''));
        if ($clientId !== '' && Uuid::isValid($clientId)) {
            $utilisateur = $this->utilisateurRepository->find($clientId);
            if ($utilisateur instanceof Utilisateur) {
                return $utilisateur;
            }
            throw new ApiException('Client introuvable.', Response::HTTP_NOT_FOUND);
        }

        $email = mb_strtolower(trim((string) ($data['client_email'] ?? $data['email'] ?? '')));
        if ($email !== '') {
            if (!filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                throw new ApiException('Adresse e-mail du client invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $existant = $this->utilisateurRepository->findOneBy(['email' => $email]);
            if ($existant instanceof Utilisateur) {
                return $existant;
            }
        }

        $nom = trim((string) ($data['client'] ?? $data['client_nom'] ?? $data['nom'] ?? ''));
        $tel = trim((string) ($data['tel'] ?? $data['telephone'] ?? ''));

        if ($nom === '') {
            throw new ApiException('Le nom du client est obligatoire.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $qb = $this->utilisateurRepository->createQueryBuilder('u')
            ->andWhere('LOWER(u.nom) = LOWER(:nom)')
            ->setParameter('nom', $nom);
        if ($tel !== '') {
            $qb->andWhere('u.telephone = :tel')->setParameter('tel', $tel);
        }
        $existant = $qb->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if ($existant instanceof Utilisateur) {
            return $existant;
        }

        if ($email === '') {
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '.', Normalisation::sansAccents($nom)), '.');
            $slug = $slug !== '' ? substr($slug, 0, 40) : 'client';
            do {
                $email = sprintf('%s.%s@smc.local', $slug, bin2hex(random_bytes(3)));
            } while ($this->utilisateurRepository->findOneBy(['email' => $email]) !== null);
        }
        if (mb_strlen($tel) > 20) {
            throw new ApiException('Le numéro de téléphone ne doit pas dépasser 20 caractères.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $utilisateur = (new Utilisateur())
            ->setNom(mb_substr($nom, 0, 100))
            ->setEmail($email)
            ->setTelephone($tel !== '' ? $tel : null)
            ->setRole(Utilisateur::ROLE_CLIENT)
            ->setActif(true)
            ->setCreatedAt(new \DateTimeImmutable());
        $utilisateur->setMotDePasseHash(
            $this->passwordHasher->hashPassword($utilisateur, bin2hex(random_bytes(16))),
        );
        $this->entityManager->persist($utilisateur);

        return $utilisateur;
    }

    private function trouverMarqueParNom(string $nom): ?Marque
    {
        return $this->marqueRepository->createQueryBuilder('m')
            ->andWhere('LOWER(m.nom) = LOWER(:nom)')
            ->setParameter('nom', $nom)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function trouverCategorieParNom(string $nom): ?Categorie
    {
        return $this->categorieRepository->createQueryBuilder('c')
            ->andWhere('LOWER(c.nom) = LOWER(:nom)')
            ->setParameter('nom', $nom)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function libelleCarburant(string $code): string
    {
        return match ($code) {
            'diesel' => 'Diesel',
            'essence' => 'Essence',
            'hybride' => 'Hybride',
            'electrique' => 'Électrique',
            'gpl' => 'GPL',
            default => ucfirst($code),
        };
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
