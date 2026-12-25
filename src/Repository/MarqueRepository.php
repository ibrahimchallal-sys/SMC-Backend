<?php

namespace App\Repository;

use App\Entity\Marque;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Marque>
 */
class MarqueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Marque::class);
    }

    public function nomDejaUtilise(string $nom, ?string $idAExclure = null): bool
    {
        $qb = $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('LOWER(m.nom) = LOWER(:nom)')
            ->setParameter('nom', $nom);

        if ($idAExclure !== null) {
            $qb->andWhere('m.id != :id')->setParameter('id', $idAExclure);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function countVehicules(Marque $marque): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(v.id)')
            ->from(\App\Entity\Vehicule::class, 'v')
            ->andWhere('v.marque = :marque')
            ->setParameter('marque', $marque)
            ->getQuery()
            ->getSingleScalarResult();
    }
}