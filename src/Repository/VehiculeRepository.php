<?php

namespace App\Repository;

use App\Entity\Vehicule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Vehicule>
 */
class VehiculeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Vehicule::class);
    }

    public function findOneWithRelations(string $id): ?Vehicule
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->createQueryBuilder('v')
            ->leftJoin('v.marque', 'm')->addSelect('m')
            ->leftJoin('v.categorie', 'c')->addSelect('c')
            ->leftJoin('v.typeCarburantRef', 'tc')->addSelect('tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')->addSelect('bv')
            ->andWhere('v.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<Vehicule>
     */
    public function findAllWithRelations(): array
    {
        return $this->createQueryBuilder('v')
            ->leftJoin('v.marque', 'm')->addSelect('m')
            ->leftJoin('v.categorie', 'c')->addSelect('c')
            ->leftJoin('v.typeCarburantRef', 'tc')->addSelect('tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')->addSelect('bv')
            ->orderBy('v.matricule', 'ASC')
            ->addOrderBy('v.modele', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Vrai si un véhicule porte déjà cette matricule (hors véhicule exclu).
     */
    public function matriculeDejaUtilisee(string $matricule, ?string $idAExclure = null): bool
    {
        $qb = $this->createQueryBuilder('v')
            ->select('COUNT(v.id)')
            ->andWhere('LOWER(v.matricule) = LOWER(:matricule)')
            ->setParameter('matricule', $matricule);

        if ($idAExclure !== null) {
            $qb->andWhere('v.id != :id')->setParameter('id', $idAExclure);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Verrouille la ligne du véhicule (SELECT ... FOR UPDATE) puis la recharge avec
     * ses relations. À appeler impérativement à l'intérieur d'une transaction.
     */
    public function verrouiller(string $id): ?Vehicule
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $verrou = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM vehicules WHERE id = :id FOR UPDATE',
            ['id' => $id],
        );

        if ($verrou === false) {
            return null;
        }

        return $this->findOneWithRelations($id);
    }

    /**
     * @param array<string, mixed> $filtres
     *
     * @return list<Vehicule>
     */
    public function search(array $filtres = []): array
    {
        $qb = $this->createQueryBuilder('v')
            ->leftJoin('v.marque', 'm')->addSelect('m')
            ->leftJoin('v.categorie', 'c')->addSelect('c')
            ->leftJoin('v.typeCarburantRef', 'tc')->addSelect('tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')->addSelect('bv');

        $q = trim((string) ($filtres['q'] ?? ''));
        if ($q !== '') {
            $qb->andWhere(
                'LOWER(v.modele) LIKE :q'
                . " OR LOWER(v.matricule) LIKE :q"
                . " OR LOWER(COALESCE(m.nom, '')) LIKE :q"
                . " OR LOWER(COALESCE(c.nom, '')) LIKE :q"
                . " OR LOWER(COALESCE(c.description, '')) LIKE :q"
                . " OR LOWER(COALESCE(v.typeVoiture, '')) LIKE :q"
                . " OR LOWER(COALESCE(tc.libelle, '')) LIKE :q"
                . " OR LOWER(COALESCE(bv.libelle, '')) LIKE :q"
                . " OR LOWER(COALESCE(v.description, '')) LIKE :q"
            )->setParameter('q', '%' . mb_strtolower($q) . '%');
        }

        $this->appliquerFiltreTexteOuId($qb, 'm', 'nom', 'marque', (string) ($filtres['marque'] ?? ''));

        $categorie = trim((string) ($filtres['categorie'] ?? ''));
        if ($categorie !== '') {
            if (Uuid::isValid($categorie)) {
                $qb->andWhere('c.id = :categorie')->setParameter('categorie', $categorie);
            } else {
                $qb->andWhere('LOWER(COALESCE(c.nom, \'\')) = LOWER(:categorie) OR LOWER(COALESCE(c.description, \'\')) = LOWER(:categorie)')
                    ->setParameter('categorie', $categorie);
            }
        }

        $carburant = trim((string) ($filtres['carburant'] ?? ''));
        if ($carburant !== '') {
            $qb->andWhere('LOWER(v.typeCarburant) = LOWER(:carburant) OR LOWER(COALESCE(tc.libelle, \'\')) = LOWER(:carburant)')
                ->setParameter('carburant', $carburant);
        }

        $boite = trim((string) ($filtres['boite'] ?? ''));
        if ($boite !== '') {
            $qb->andWhere('LOWER(v.boiteVitesse) = LOWER(:boite) OR LOWER(COALESCE(bv.libelle, \'\')) = LOWER(:boite)')
                ->setParameter('boite', $boite);
        }

        $etat = trim((string) ($filtres['etat'] ?? ''));
        if ($etat !== '') {
            $qb->andWhere('LOWER(v.etat) = LOWER(:etat)')
                ->setParameter('etat', $etat);
        }

        if (isset($filtres['debut'], $filtres['fin'])) {
            $qb->andWhere(
                'NOT EXISTS ('
                . 'SELECT r.id FROM App\Entity\Reservation r'
                . ' WHERE r.vehicule = v'
                . ' AND r.statut IN (:statutsActifs)'
                . ' AND r.dateDebut < :fin'
                . ' AND r.dateFinPrevue > :debut'
                . ')'
            )
                ->setParameter('statutsActifs', [
                    \App\Entity\Reservation::STATUT_EN_ATTENTE,
                    \App\Entity\Reservation::STATUT_CONFIRMEE,
                    \App\Entity\Reservation::STATUT_EN_COURS,
                ])
                ->setParameter('fin', $filtres['fin'])
                ->setParameter('debut', $filtres['debut']);
        }

        switch ($filtres['tri'] ?? 'defaut') {
            case 'prix-asc':
                $qb->orderBy('v.prixJour', 'ASC');
                break;
            case 'prix-desc':
                $qb->orderBy('v.prixJour', 'DESC');
                break;
            case 'km':
                $qb->orderBy('v.kilometrage', 'ASC');
                break;
            default:
                $qb->orderBy('v.matricule', 'ASC')->addOrderBy('v.modele', 'ASC');
        }

        if (isset($filtres['limit']) && $filtres['limit'] !== null && $filtres['limit'] !== '') {
            $limit = max(1, min(100, (int) $filtres['limit']));
            $qb->setMaxResults($limit);
        }

        /** @var list<Vehicule> $resultats */
        $resultats = $qb->getQuery()->getResult();

        return $resultats;
    }

    private function appliquerFiltreTexteOuId(QueryBuilder $qb, string $alias, string $colonne, string $parametre, string $valeur): void
    {
        $valeur = trim($valeur);
        if ($valeur === '') {
            return;
        }

        if (Uuid::isValid($valeur)) {
            $qb->andWhere(sprintf('%s.id = :%s', $alias, $parametre))
                ->setParameter($parametre, $valeur);

            return;
        }

        $qb->andWhere(sprintf('LOWER(COALESCE(%s.%s, \'\')) = LOWER(:%s)', $alias, $colonne, $parametre))
            ->setParameter($parametre, $valeur);
    }

    /**
     * Retourne tous les véhicules disponibles (état = 'disponible') pour un client,
     * triés par matricule puis modèle.
     *
     * @return list<Vehicule>
     */
    public function findAllDisponiblesPourClient(): array
    {
        return $this->createQueryBuilder('v')
            ->leftJoin('v.marque', 'm')->addSelect('m')
            ->leftJoin('v.categorie', 'c')->addSelect('c')
            ->leftJoin('v.typeCarburantRef', 'tc')->addSelect('tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')->addSelect('bv')
            ->andWhere('LOWER(v.etat) = LOWER(:etat)')
            ->setParameter('etat', 'disponible')
            ->orderBy('v.matricule', 'ASC')
            ->addOrderBy('v.modele', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
