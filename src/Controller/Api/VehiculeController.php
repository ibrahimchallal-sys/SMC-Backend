<?php

namespace App\Controller\Api;

use App\Entity\Vehicule;
use App\Repository\VehiculeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/vehicules', name: 'api_vehicules_')]
class VehiculeController extends AbstractController
{
    public function __construct(
        private readonly VehiculeRepository $vehiculeRepository,
    ) {
    }

    /**
     * Liste des véhicules (filtres optionnels : q, marque, categorie, carburant, boite,
     * etat, tri, limit, debut + fin pour la disponibilité sur une période).
     */
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $filtres = [
            'q' => trim((string) $request->query->get('q', '')),
            'marque' => trim((string) $request->query->get('marque', '')),
            'categorie' => trim((string) $request->query->get('categorie', '')),
            'carburant' => trim((string) $request->query->get('carburant', '')),
            'boite' => trim((string) $request->query->get('boite', '')),
            'etat' => trim((string) $request->query->get('etat', '')),
            'tri' => trim((string) $request->query->get('tri', 'defaut')),
            'limit' => $request->query->get('limit'),
        ];

        $debut = $request->query->get('debut');
        $fin = $request->query->get('fin');

        if (($debut !== null) !== ($fin !== null)) {
            return $this->json(['error' => 'Les paramètres debut et fin doivent être fournis ensemble.'], Response::HTTP_BAD_REQUEST);
        }

        if ($debut !== null && $fin !== null) {
            $dateDebut = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $debut);
            $dateFin = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $fin);

            if (
                $dateDebut === false || $dateDebut->format('Y-m-d') !== (string) $debut
                || $dateFin === false || $dateFin->format('Y-m-d') !== (string) $fin
            ) {
                return $this->json(['error' => 'Les dates debut et fin doivent être au format YYYY-MM-DD.'], Response::HTTP_BAD_REQUEST);
            }

            if ($dateFin <= $dateDebut) {
                return $this->json(['error' => 'La date de fin doit être postérieure à la date de début.'], Response::HTTP_BAD_REQUEST);
            }

            $filtres['debut'] = $dateDebut;
            $filtres['fin'] = $dateFin;
        }

        $vehicules = $this->vehiculeRepository->search($filtres);

        return $this->json(array_map($this->serializeVehicule(...), $vehicules));
    }

    /**
     * Détail d'un véhicule.
     */
    #[Route('/{id}', name: 'show', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $vehicule = $this->vehiculeRepository->findOneWithRelations($id);

        if (!$vehicule instanceof Vehicule) {
            return $this->json(['error' => 'Véhicule introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->serializeVehicule($vehicule));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeVehicule(Vehicule $vehicule): array
    {
        $categorie = $vehicule->getCategorie();
        $marque = $vehicule->getMarque();
        $typeCarburant = $vehicule->getTypeCarburantRef();
        $boiteVitesse = $vehicule->getBoiteVitesseRef();

        return [
            'id' => $vehicule->getId()?->toRfc4122(),
            'matricule' => $vehicule->getMatricule(),
            'modele' => $vehicule->getModele(),
            'prix_jour' => (float) $vehicule->getPrixJour(),
            'etat' => $vehicule->getEtat(),
            'image_url' => $vehicule->getImageUrl(),
            'description' => $vehicule->getDescription(),
            'marque_id' => $marque?->getId()?->toRfc4122(),
            'marque' => $marque?->getNom(),
            'categorie_id' => $categorie?->getId()?->toRfc4122(),
            'categorie' => $categorie?->getDescription(),
            'created_at' => $vehicule->getCreatedAt()?->format(\DATE_ATOM),
            'kilometrage' => $vehicule->getKilometrage(),
            'type_carburant' => $vehicule->getTypeCarburant(),
            'type_carburant_id' => $typeCarburant?->getId()?->toRfc4122(),
            'type_carburant_libelle' => $typeCarburant?->getLibelle(),
            'boite_vitesse' => $vehicule->getBoiteVitesse(),
            'boite_vitesse_id' => $boiteVitesse?->getId()?->toRfc4122(),
            'boite_vitesse_libelle' => $boiteVitesse?->getLibelle(),
            'type_voiture' => $vehicule->getTypeVoiture(),
        ];
    }
}
