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
     * Toutes les réservations avec véhicule, client, pénalité et caution.
     *
     * @return list<Reservation>
     */
    public function findAllWithRelations(): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('v', 'm', 'c', 'tc', 'bv', 'u', 'p', 'ca')
            ->join('r.vehicule', 'v')
            ->leftJoin('v.marque', 'm')
            ->leftJoin('v.categorie', 'c')
            ->leftJoin('v.typeCarburantRef', 'tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')
            ->join('r.utilisateur', 'u')
            ->leftJoin('r.penalite', 'p')
            ->leftJoin('r.caution', 'ca')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.dateDebut', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Une réservation par son id, avec toutes ses relations.
     */
    public function findOneWithRelations(string $id): ?Reservation
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->createQueryBuilder('r')
            ->addSelect('v', 'm', 'c', 'tc', 'bv', 'u', 'p', 'ca')
            ->join('r.vehicule', 'v')
            ->leftJoin('v.marque', 'm')
            ->leftJoin('v.categorie', 'c')
            ->leftJoin('v.typeCarburantRef', 'tc')
            ->leftJoin('v.boiteVitesseRef', 'bv')
            ->join('r.utilisateur', 'u')
            ->leftJoin('r.penalite', 'p')
            ->leftJoin('r.caution', 'ca')
            ->andWhere('r.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Retrouve une réservation à partir de son numéro de dossier (R-XXXXXXXX).
     */
    public function findOneByDossier(string $dossier): ?Reservation
    {
        $dossier = strtoupper(trim($dossier));
        if ($dossier === '') {
            return null;
        }

        foreach ($this->findAllWithRelations() as $reservation) {
            if ($reservation->getDossier() === $dossier) {
                return $reservation;
            }
        }

        return null;
    }

    public function countForVehicule(Vehicule $vehicule): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.vehicule = :vehicule')
            ->setParameter('vehicule', $vehicule)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countForUtilisateur(Utilisateur $utilisateur): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.utilisateur = :utilisateur')
            ->setParameter('utilisateur', $utilisateur)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Réservations actives (en attente, confirmées, en cours) chevauchant [debut, fin].
     *
     * @return list<Reservation>
     */
    public function findActivesEntre(\DateTimeImmutable $debut, \DateTimeImmutable $fin): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('v', 'u')
            ->join('r.vehicule', 'v')
            ->join('r.utilisateur', 'u')
            ->andWhere('r.statut IN (:statuts)')
            ->andWhere('r.dateDebut <= :fin')
            ->andWhere('r.dateFinPrevue >= :debut')
            ->setParameter('statuts', [
                Reservation::STATUT_EN_ATTENTE,
                Reservation::STATUT_CONFIRMEE,
                Reservation::STATUT_EN_COURS,
            ])
            ->setParameter('debut', $debut)
            ->setParameter('fin', $fin)
            ->orderBy('r.dateDebut', 'ASC')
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
