<?php

namespace App\Repository;

use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Reservation>
 */
class ReservationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reservation::class);
    }

    /**
     * Toutes les réservations d'un utilisateur avec véhicule, pénalité et caution.
     *
     * @return list<Reservation>
     */
    public function findByUtilisateurWithRelations(Utilisateur $utilisateur): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('v', 'm', 'c', 'tc', 'bv', 'p', 'ca')
            ->join('r.vehicule', 'v')
            ->leftJoin('v.marque', 'm')
            ->leftJoin('v.categorie', 'c')
            ->leftJoin('v.typeCarburantRef', 'tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')
            ->leftJoin('r.penalite', 'p')
            ->leftJoin('r.caution', 'ca')
            ->andWhere('r.utilisateur = :utilisateur')
            ->setParameter('utilisateur', $utilisateur)
            ->orderBy('r.dateDebut', 'DESC')
            ->addOrderBy('r.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Une réservation précise, limitée au propriétaire (protection contre l'IDOR).
     */
    public function findOneByUtilisateurEtId(Utilisateur $utilisateur, string $id, bool $rafraichir = false): ?Reservation
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $query = $this->createQueryBuilder('r')
            ->addSelect('v', 'm', 'c', 'tc', 'bv', 'p', 'ca')
            ->join('r.vehicule', 'v')
            ->leftJoin('v.marque', 'm')
            ->leftJoin('v.categorie', 'c')
            ->leftJoin('v.typeCarburantRef', 'tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')
            ->leftJoin('r.penalite', 'p')
            ->leftJoin('r.caution', 'ca')
            ->andWhere('r.id = :id')
            ->andWhere('r.utilisateur = :utilisateur')
            ->setParameter('id', $id)
            ->setParameter('utilisateur', $utilisateur)
            ->getQuery();

        if ($rafraichir) {
            $query->setHint(Query::HINT_REFRESH, true);
        }

        return $query->getOneOrNullResult();
    }

    /**
     * Vrai si le véhicule a déjà une réservation active sur [debut, fin).
     */
    public function existeChevauchement(
        Vehicule $vehicule,
        \DateTimeImmutable $debut,
        \DateTimeImmutable $fin,
        ?Uuid $reservationAExclure = null,
    ): bool {
        $qb = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.vehicule = :vehicule')
            ->andWhere('r.statut IN (:statuts)')
            ->andWhere('r.dateDebut < :fin')
            ->andWhere('r.dateFinPrevue > :debut')
            ->setParameter('vehicule', $vehicule)
            ->setParameter('statuts', [
                Reservation::STATUT_EN_ATTENTE,
                Reservation::STATUT_CONFIRMEE,
                Reservation::STATUT_EN_COURS,
            ])
            ->setParameter('fin', $fin)
            ->setParameter('debut', $debut);

        if ($reservationAExclure !== null) {
            $qb->andWhere('r.id != :aExclure')->setParameter('aExclure', $reservationAExclure);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }
}
