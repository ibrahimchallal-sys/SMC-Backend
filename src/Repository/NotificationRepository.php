<?php

namespace App\Repository;

use App\Entity\Notification;
use App\Entity\Utilisateur;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    /**
     * Dernières notifications d'un utilisateur.
     *
     * @return list<Notification>
     */
    public function findByUtilisateur(Utilisateur $utilisateur, int $limit = 30): array
    {
        return $this->createQueryBuilder('n')
            ->andWhere('n.utilisateur = :utilisateur')
            ->setParameter('utilisateur', $utilisateur)
            ->orderBy('n.dateEnvoi', 'DESC')
            ->addOrderBy('n.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Passe toutes les notifications non lues de l'utilisateur à « lue ».
     *
     * @return int nombre de notifications modifiées (flush à la charge de l'appelant)
     */
    public function marquerToutesLues(Utilisateur $utilisateur): int
    {
        /** @var list<Notification> $notifications */
        $notifications = $this->createQueryBuilder('n')
            ->andWhere('n.utilisateur = :utilisateur')
            ->andWhere('(n.lue = false OR n.lue IS NULL)')
            ->setParameter('utilisateur', $utilisateur)
            ->getQuery()
            ->getResult();

        foreach ($notifications as $notification) {
            $notification->setLue(true);
        }

        return count($notifications);
    }
}
