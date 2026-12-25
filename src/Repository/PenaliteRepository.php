<?php

namespace App\Repository;

use App\Entity\Penalite;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Penalite>
 */
class PenaliteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Penalite::class);
    }

    /**
     * @return list<Penalite>
     */
    public function findAllAvecRelations(): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('r', 'u', 'v')
            ->join('p.reservation', 'r')
            ->join('r.utilisateur', 'u')
            ->join('r.vehicule', 'v')
            ->orderBy('p.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneAvecRelations(string $id): ?Penalite
    {
        if (!\Symfony\Component\Uid\Uuid::isValid($id)) {
            return null;
        }

        return $this->createQueryBuilder('p')
            ->addSelect('r', 'u', 'v')
            ->join('p.reservation', 'r')
            ->join('r.utilisateur', 'u')
            ->join('r.vehicule', 'v')
            ->andWhere('p.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }
}