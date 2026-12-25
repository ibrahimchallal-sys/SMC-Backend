<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Caution;
use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use App\Exception\ReservationException;
use App\Service\NotificationService;
use App\Service\PenaliteService;
use App\Service\ReservationGestionService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ReservationGestionServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;
    private NotificationService&MockObject $notifications;
    private PenaliteService&MockObject $penalites;
    private ReservationGestionService $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->notifications = $this->createMock(NotificationService::class);
        $this->penalites = $this->createMock(PenaliteService::class);
        $this->service = new ReservationGestionService(
            $this->entityManager,
            $this->notifications,
            $this->penalites,
        );
    }

    public function testConfirmerPasseUneReservationEnAttenteEnConfirmee(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_ATTENTE);

        $this->notifications->expects(self::once())->method('envoyer')
            ->with($reservation->getUtilisateur(), self::stringContains('confirmée'));
        $this->entityManager->expects(self::once())->method('flush');

        $this->service->confirmer($reservation);

        self::assertSame(Reservation::STATUT_CONFIRMEE, $reservation->getStatut());
    }

    public function testConfirmerRefuseUneReservationQuiNestPasEnAttente(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_CONFIRMEE);
        $this->notifications->expects(self::never())->method('envoyer');
        $this->entityManager->expects(self::never())->method('flush');

        try {
            $this->service->confirmer($reservation);
            self::fail('Une ReservationException était attendue.');
        } catch (ReservationException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }
    }

    public function testRefuserExigeUnMotifEtAnnuleLaReservation(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_ATTENTE);

        try {
            $this->service->refuser($reservation, '   ');
            self::fail('Un motif vide doit être refusé.');
        } catch (ReservationException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }

        $this->notifications->expects(self::once())->method('envoyer')
            ->with($reservation->getUtilisateur(), self::stringContains('Permis non valide'));
        $this->entityManager->expects(self::once())->method('flush');

        $this->service->refuser($reservation, 'Permis non valide');

        self::assertSame(Reservation::STATUT_ANNULEE, $reservation->getStatut());
        self::assertSame('Permis non valide', $reservation->getMotifRefus());
    }

    public function testEnregistrerDepartMetAJourVehiculeReservationEtCreeLaCaution(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_CONFIRMEE);
        $vehicule = $reservation->getVehicule();
        self::assertNotNull($vehicule);

        $this->entityManager->expects(self::once())->method('persist')
            ->with(self::isInstanceOf(Caution::class));
        $this->entityManager->expects(self::once())->method('flush');
        $this->notifications->expects(self::once())->method('envoyer')
            ->with($reservation->getUtilisateur(), self::stringContains('a démarré'));

        $this->service->enregistrerDepart($reservation, [
            'km' => 12000,
            'carburant' => '100%',
            'controles' => ['Pneus OK', 'Freins OK'],
            'remarques' => 'RAS',
        ]);

        self::assertSame(Reservation::STATUT_EN_COURS, $reservation->getStatut());
        self::assertSame(12000, $reservation->getDepartKm());
        self::assertSame('100%', $reservation->getDepartCarburant());
        self::assertSame(['Pneus OK', 'Freins OK'], $reservation->getDepartControles());
        self::assertSame('RAS', $reservation->getDepartRemarques());
        self::assertSame('loue', $vehicule->getEtat());
        self::assertSame(12000, $vehicule->getKilometrage());

        $caution = $reservation->getCaution();
        self::assertInstanceOf(Caution::class, $caution);
        self::assertSame(Caution::STATUT_ENCAISSEE, $caution->getStatut());
        self::assertSame('4500.00', $caution->getMontant());
    }

    public function testEnregistrerDepartRefuseUnKilometrageInferieurAuCompteur(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_CONFIRMEE);
        $this->entityManager->expects(self::never())->method('flush');

        try {
            $this->service->enregistrerDepart($reservation, ['km' => 9999]);
            self::fail('Un kilométrage inférieur au compteur doit être refusé.');
        } catch (ReservationException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }

        self::assertSame(Reservation::STATUT_CONFIRMEE, $reservation->getStatut());
    }

    public function testEnregistrerDepartRefuseUneReservationNonConfirmee(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_ATTENTE);

        try {
            $this->service->enregistrerDepart($reservation, ['km' => 12000]);
            self::fail('Le départ doit exiger une réservation confirmée.');
        } catch (ReservationException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }
    }

    public function testEnregistrerRetourClotureLaLocationEtSignaleUnBesoinTechnique(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_COURS);
        $reservation->setDepartKm(12000);
        $vehicule = $reservation->getVehicule();
        self::assertNotNull($vehicule);
        $vehicule->setKilometrage(12000)->setEtat('loue');

        $penalite = (new Penalite())
            ->setReservation($reservation)
            ->setJoursRetard(2)
            ->setMontant('1225.00')
            ->setTaux('1.75');
        $this->penalites->expects(self::once())->method('appliquerRetard')
            ->with($reservation, self::isInstanceOf(\DateTimeImmutable::class))
            ->willReturn($penalite);
        $this->entityManager->expects(self::once())->method('flush');
        $this->notifications->expects(self::once())->method('envoyer')
            ->with($reservation->getUtilisateur(), self::stringContains('2 jour(s)'));

        $this->service->enregistrerRetour($reservation, [
            'km' => 12500,
            'carburant' => '75%',
            'etat' => 'Bon',
            'frais' => 50,
            'tech' => true,
            'note' => 'Plaquettes à vérifier',
        ]);

        self::assertSame(Reservation::STATUT_TERMINEE, $reservation->getStatut());
        self::assertNotNull($reservation->getDateRetour());
        self::assertSame(12500, $reservation->getRetourKm());
        self::assertSame('75%', $reservation->getRetourCarburant());
        self::assertSame('Bon', $reservation->getRetourEtat());
        self::assertSame('50.00', $reservation->getFraisSupplementaires());
        self::assertSame('disponible', $vehicule->getEtat());
        self::assertSame(12500, $vehicule->getKilometrage());
        self::assertContains('Plaquettes à vérifier', $vehicule->getBesoinsTechniques());
    }

    public function testEnregistrerRetourRefuseDesFraisNegatifs(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_COURS);
        $reservation->setDepartKm(12000);
        $this->entityManager->expects(self::never())->method('flush');

        try {
            $this->service->enregistrerRetour($reservation, ['km' => 12500, 'frais' => -10]);
            self::fail('Des frais négatifs doivent être refusés.');
        } catch (ReservationException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    public function testEnregistrerRetourRefuseUnKilometrageInferieurAuDepart(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_COURS);
        $reservation->setDepartKm(12000);

        try {
            $this->service->enregistrerRetour($reservation, ['km' => 11999]);
            self::fail('Un kilométrage inférieur au départ doit être refusé.');
        } catch (ReservationException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    public function testChangerStatutVersTermineeAppliqueLeRetardEtLibereLeVehicule(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_COURS);
        $vehicule = $reservation->getVehicule();
        self::assertNotNull($vehicule);
        $vehicule->setEtat('loue');

        $this->penalites->expects(self::once())->method('appliquerRetard')
            ->with($reservation, self::isInstanceOf(\DateTimeImmutable::class))
            ->willReturn(null);
        $this->notifications->expects(self::once())->method('envoyer');
        $this->entityManager->expects(self::once())->method('flush');

        $this->service->changerStatut(
            $reservation,
            Reservation::STATUT_TERMINEE,
            null,
            new \DateTimeImmutable('2026-12-24'),
        );

        self::assertSame(Reservation::STATUT_TERMINEE, $reservation->getStatut());
        self::assertSame('2026-12-24', $reservation->getDateRetour()?->format('Y-m-d'));
        self::assertSame('disponible', $vehicule->getEtat());
    }

    public function testChangerStatutVersEnCoursMetLeVehiculeEnLocation(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_CONFIRMEE);
        $vehicule = $reservation->getVehicule();
        self::assertNotNull($vehicule);

        $this->entityManager->expects(self::once())->method('persist')
            ->with(self::isInstanceOf(Caution::class));
        $this->notifications->expects(self::once())->method('envoyer');
        $this->entityManager->expects(self::once())->method('flush');

        $this->service->changerStatut($reservation, Reservation::STATUT_EN_COURS);

        self::assertSame(Reservation::STATUT_EN_COURS, $reservation->getStatut());
        self::assertSame('loue', $vehicule->getEtat());
        self::assertInstanceOf(Caution::class, $reservation->getCaution());
    }

    public function testChangerStatutVersAnnuleeConserveLeMotif(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_EN_ATTENTE);

        $this->notifications->expects(self::once())->method('envoyer');
        $this->entityManager->expects(self::once())->method('flush');

        $this->service->changerStatut($reservation, Reservation::STATUT_ANNULEE, 'Indisponible');

        self::assertSame(Reservation::STATUT_ANNULEE, $reservation->getStatut());
        self::assertSame('Indisponible', $reservation->getMotifRefus());
    }

    public function testChangerStatutNeFaitRienSiLeStatutEstIdentique(): void
    {
        $reservation = $this->reservation(Reservation::STATUT_CONFIRMEE);
        $this->entityManager->expects(self::never())->method('flush');
        $this->notifications->expects(self::never())->method('envoyer');

        $this->service->changerStatut($reservation, Reservation::STATUT_CONFIRMEE);

        self::assertSame(Reservation::STATUT_CONFIRMEE, $reservation->getStatut());
    }

    private function reservation(string $statut): Reservation
    {
        $utilisateur = (new Utilisateur())
            ->setNom('Sara Client')
            ->setEmail('sara@example.test')
            ->setRole(Utilisateur::ROLE_CLIENT)
            ->setActif(true);
        $vehicule = (new Vehicule())
            ->setModele('Clio')
            ->setMatricule('123-A-1')
            ->setPrixJour('350.00')
            ->setCaution('4500.00')
            ->setEtat('disponible')
            ->setKilometrage(10000);

        return (new Reservation())
            ->setUtilisateur($utilisateur)
            ->setVehicule($vehicule)
            ->setDateDebut(new \DateTimeImmutable('today'))
            ->setDateFinPrevue((new \DateTimeImmutable('today'))->modify('+3 days'))
            ->setStatut($statut)
            ->setPrixJour('350.00')
            ->setCreatedAt(new \DateTimeImmutable());
    }
}
