<?php

namespace App\Repository;

use App\Entity\Categorie;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Categorie>
 */
class CategorieRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Categorie::class);
    }

    public function nomDejaUtilise(string $nom, ?string $idAExclure = null): bool
    {
        $qb = $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('LOWER(c.nom) = LOWER(:nom)')
            ->setParameter('nom', $nom);

        if ($idAExclure !== null) {
            $qb->andWhere('c.id != :id')->setParameter('id', $idAExclure);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function countVehicules(Categorie $categorie): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(v.id)')
            ->from(\App\Entity\Vehicule::class, 'v')
            ->andWhere('v.categorie = :categorie')
            ->setParameter('categorie', $categorie)
            ->getQuery()
            ->getSingleScalarResult();
    }
}