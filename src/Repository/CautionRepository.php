<?php

namespace App\Repository;

use App\Entity\Caution;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Caution>
 */
class CautionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Caution::class);
    }

    /**
     * @return list<Caution>
     */
    public function findAllAvecRelations(): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('r', 'u', 'v')
            ->join('c.reservation', 'r')
            ->join('r.utilisateur', 'u')
            ->join('r.vehicule', 'v')
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneAvecRelations(string $id): ?Caution
    {
        if (!\Symfony\Component\Uid\Uuid::isValid($id)) {
            return null;
        }

        return $this->createQueryBuilder('c')
            ->addSelect('r', 'u', 'v')
            ->join('c.reservation', 'r')
            ->join('r.utilisateur', 'u')
            ->join('r.vehicule', 'v')
            ->andWhere('c.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }
}