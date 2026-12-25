<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Service\NotificationService;
use App\Service\PenaliteService;
use App\Service\Serialiseur;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PenaliteServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;
    private NotificationService&MockObject $notifications;
    private Serialiseur&MockObject $serialiseur;
    private PenaliteService $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->notifications = $this->createMock(NotificationService::class);
        $this->serialiseur = $this->createMock(Serialiseur::class);
        $this->serialiseur->method('tauxPenalite')->willReturn(1.5);
        $this->service = new PenaliteService($this->entityManager, $this->serialiseur, $this->notifications);
    }

    public function testJoursRetardCompteLesJoursEntamesApresLaDatePrevue(): void
    {
        $reservation = $this->reservation('350.00', '2026-12-18');

        self::assertSame(0, $this->service->joursRetard($reservation, new \DateTimeImmutable('2026-12-17')));
        self::assertSame(0, $this->service->joursRetard($reservation, new \DateTimeImmutable('2026-12-18')));
        self::assertSame(0, $this->service->joursRetard($reservation, new \DateTimeImmutable('2026-12-18 23:59')));
        self::assertSame(1, $this->service->joursRetard($reservation, new \DateTimeImmutable('2026-12-19')));
        self::assertSame(3, $this->service->joursRetard($reservation, new \DateTimeImmutable('2026-12-21 08:00')));
    }

    public function testCalculerMontant(): void
    {
        self::assertSame('1575.00', $this->service->calculerMontant(3, '350.00', 1.5));
        self::assertSame('1225.00', $this->service->calculerMontant(2, '350.00', 1.75));
        self::assertSame('0.00', $this->service->calculerMontant(0, '350.00', 1.5));
        self::assertSame('30.03', $this->service->calculerMontant(2, '10.01', 1.5));
    }

    public function testAppliquerRetardCreeLaPenaliteEtNotifieLeClient(): void
    {
        $reservation = $this->reservation('350.00', '2026-12-18');

        $this->entityManager->expects(self::once())->method('persist')
            ->with(self::isInstanceOf(Penalite::class));
        $this->notifications->expects(self::once())->method('envoyer')
            ->with($reservation->getUtilisateur(), self::stringContains('2 jour(s) de retard'));

        $penalite = $this->service->appliquerRetard($reservation, new \DateTimeImmutable('2026-12-20'));

        self::assertInstanceOf(Penalite::class, $penalite);
        self::assertSame(2, $penalite->getJoursRetard());
        self::assertSame('1050.00', $penalite->getMontant());
        self::assertSame('1.50', $penalite->getTaux());
        self::assertSame(Penalite::STATUT_A_PAYER, $penalite->getStatut());
        self::assertSame($reservation, $penalite->getReservation());
        self::assertSame($penalite, $reservation->getPenalite());
    }

    public function testAppliquerRetardMetAJourUnePenaliteExistanteSansLaDupliquer(): void
    {
        $reservation = $this->reservation('350.00', '2026-12-18');
        $existante = (new Penalite())
            ->setReservation($reservation)
            ->setJoursRetard(1)
            ->setTaux('1.50')
            ->setMontant('525.00')
            ->setStatut(Penalite::STATUT_A_PAYER);
        $reservation->setPenalite($existante);

        $this->entityManager->expects(self::never())->method('persist');
        $this->notifications->expects(self::once())->method('envoyer')
            ->with($reservation->getUtilisateur(), self::stringContains('mise à jour'));

        $penalite = $this->service->appliquerRetard($reservation, new \DateTimeImmutable('2026-12-20'));

        self::assertSame($existante, $penalite);
        self::assertSame(2, $penalite?->getJoursRetard());
        self::assertSame('1050.00', $penalite?->getMontant());
    }

    public function testAppliquerRetardNeNotifiePasSiLeRetardNAugmentePas(): void
    {
        $reservation = $this->reservation('350.00', '2026-12-18');
        $existante = (new Penalite())
            ->setReservation($reservation)
            ->setJoursRetard(3)
            ->setTaux('1.50')
            ->setMontant('1575.00');
        $reservation->setPenalite($existante);

        $this->entityManager->expects(self::never())->method('persist');
        $this->notifications->expects(self::never())->method('envoyer');

        $penalite = $this->service->appliquerRetard($reservation, new \DateTimeImmutable('2026-12-20'));

        self::assertSame(3, $penalite?->getJoursRetard());
        self::assertSame('1575.00', $penalite?->getMontant());
    }

    public function testAppliquerRetardNeFaitRienSiLeRetourEstDansLesTemps(): void
    {
        $reservation = $this->reservation('350.00', '2026-12-22');

        $this->entityManager->expects(self::never())->method('persist');
        $this->notifications->expects(self::never())->method('envoyer');

        self::assertNull($this->service->appliquerRetard($reservation, new \DateTimeImmutable('2026-12-20')));
        self::assertNull($reservation->getPenalite());
    }

    private function reservation(string $prixJour, string $dateFinPrevue): Reservation
    {
        $utilisateur = (new Utilisateur())
            ->setNom('Client Test')
            ->setEmail('client.test@example.test')
            ->setRole(Utilisateur::ROLE_CLIENT)
            ->setActif(true);

        return (new Reservation())
            ->setUtilisateur($utilisateur)
            ->setStatut(Reservation::STATUT_EN_COURS)
            ->setPrixJour($prixJour)
            ->setDateDebut(new \DateTimeImmutable('2026-12-10'))
            ->setDateFinPrevue(new \DateTimeImmutable($dateFinPrevue))
            ->setCreatedAt(new \DateTimeImmutable('2026-12-10'));
    }
}
