<?php

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use App\Entity\Caution;
use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Util\Normalisation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalisationTest extends TestCase
{
    #[DataProvider('statutsReservation')]
    public function testStatutReservation(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::statutReservation($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function statutsReservation(): iterable
    {
        yield 'code en base' => ['en_attente', Reservation::STATUT_EN_ATTENTE];
        yield 'libellé en attente' => ['En attente', Reservation::STATUT_EN_ATTENTE];
        yield 'code compact' => ['enattente', Reservation::STATUT_EN_ATTENTE];
        yield 'confirmée' => ['Confirmée', Reservation::STATUT_CONFIRMEE];
        yield 'confirmé sans accent' => ['confirme', Reservation::STATUT_CONFIRMEE];
        yield 'en location' => ['En location', Reservation::STATUT_EN_COURS];
        yield 'en cours compact' => ['encours', Reservation::STATUT_EN_COURS];
        yield 'terminée' => ['Terminée', Reservation::STATUT_TERMINEE];
        yield 'annulée' => ['Annulée', Reservation::STATUT_ANNULEE];
        yield 'refusée' => ['Refusée', Reservation::STATUT_ANNULEE];
        yield 'inconnu' => ['statut bizarre', null];
        yield 'null' => [null, null];
    }

    public function testLibellesEtCodesCompactsDesReservations(): void
    {
        self::assertSame('enattente', Normalisation::statutReservationCompact(Reservation::STATUT_EN_ATTENTE));
        self::assertSame('confirmee', Normalisation::statutReservationCompact(Reservation::STATUT_CONFIRMEE));
        self::assertSame('encours', Normalisation::statutReservationCompact(Reservation::STATUT_EN_COURS));
        self::assertSame('terminee', Normalisation::statutReservationCompact(Reservation::STATUT_TERMINEE));
        self::assertSame('annulee', Normalisation::statutReservationCompact(Reservation::STATUT_ANNULEE));

        self::assertSame('En attente', Normalisation::statutReservationLabel(Reservation::STATUT_EN_ATTENTE));
        self::assertSame('Confirmée', Normalisation::statutReservationLabel(Reservation::STATUT_CONFIRMEE));
        self::assertSame('En location', Normalisation::statutReservationLabel(Reservation::STATUT_EN_COURS));
        self::assertSame('Terminée', Normalisation::statutReservationLabel(Reservation::STATUT_TERMINEE));
        self::assertSame('Annulée', Normalisation::statutReservationLabel(Reservation::STATUT_ANNULEE));
    }

    #[DataProvider('etatsVehicule')]
    public function testEtatVehicule(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::etatVehicule($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function etatsVehicule(): iterable
    {
        yield 'disponible' => ['Disponible', 'disponible'];
        yield 'dispo' => ['Dispo', 'disponible'];
        yield 'loué' => ['Loué', 'loue'];
        yield 'en location' => ['En location', 'loue'];
        yield 'maintenance' => ['Maintenance', 'maintenance'];
        yield 'en maintenance' => ['En maintenance', 'maintenance'];
        yield 'inconnu' => ['épave', null];
    }

    #[DataProvider('roles')]
    public function testRole(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::role($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function roles(): iterable
    {
        yield 'administrateur' => ['Administrateur', Utilisateur::ROLE_ADMINISTRATEUR];
        yield 'admin' => ['Admin', Utilisateur::ROLE_ADMINISTRATEUR];
        yield 'employé' => ['Employé', Utilisateur::ROLE_EMPLOYE];
        yield 'employe sans accent' => ['employe', Utilisateur::ROLE_EMPLOYE];
        yield 'client' => ['Client', Utilisateur::ROLE_CLIENT];
        yield 'inconnu' => ['superuser', null];
    }

    public function testLibellesDesRolesEtEtats(): void
    {
        self::assertSame('Administrateur', Normalisation::roleLabel(Utilisateur::ROLE_ADMINISTRATEUR));
        self::assertSame('Employé', Normalisation::roleLabel(Utilisateur::ROLE_EMPLOYE));
        self::assertSame('Client', Normalisation::roleLabel(Utilisateur::ROLE_CLIENT));

        self::assertSame('Disponible', Normalisation::etatVehiculeLabel('disponible'));
        self::assertSame('Loué', Normalisation::etatVehiculeLabel('loue'));
        self::assertSame('Maintenance', Normalisation::etatVehiculeLabel('maintenance'));
    }

    #[DataProvider('statutsCaution')]
    public function testStatutCaution(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::statutCaution($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function statutsCaution(): iterable
    {
        yield 'encaissée' => ['Encaissée', Caution::STATUT_ENCAISSEE];
        yield 'encaissee sans accent' => ['encaissee', Caution::STATUT_ENCAISSEE];
        yield 'en attente' => ['En attente', Caution::STATUT_EN_ATTENTE];
        yield 'restituée' => ['Restituée', Caution::STATUT_RESTITUEE];
        yield 'rendue' => ['Rendue', Caution::STATUT_RESTITUEE];
        yield 'retenue' => ['Retenue', Caution::STATUT_RETENUE];
        yield 'inconnu' => ['perdue', null];
    }

    #[DataProvider('statutsPenalite')]
    public function testStatutPenalite(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::statutPenalite($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function statutsPenalite(): iterable
    {
        yield 'à payer' => ['À payer', Penalite::STATUT_A_PAYER];
        yield 'a payer sans accent' => ['a payer', Penalite::STATUT_A_PAYER];
        yield 'apayer' => ['apayer', Penalite::STATUT_A_PAYER];
        yield 'payée' => ['Payée', Penalite::STATUT_PAYEE];
        yield 'payee sans accent' => ['payee', Penalite::STATUT_PAYEE];
        yield 'réglée' => ['Réglée', Penalite::STATUT_PAYEE];
        yield 'inconnu' => ['annulée', null];
    }

    public function testLibellesCautionsEtPenalites(): void
    {
        self::assertSame('Encaissée', Normalisation::statutCautionLabel(Caution::STATUT_ENCAISSEE));
        self::assertSame('Restituée', Normalisation::statutCautionLabel(Caution::STATUT_RESTITUEE));
        self::assertSame('Retenue', Normalisation::statutCautionLabel(Caution::STATUT_RETENUE));
        self::assertSame('En attente', Normalisation::statutCautionLabel(Caution::STATUT_EN_ATTENTE));

        self::assertSame('À payer', Normalisation::statutPenaliteLabel(Penalite::STATUT_A_PAYER));
        self::assertSame('Payée', Normalisation::statutPenaliteLabel(Penalite::STATUT_PAYEE));
    }

    #[DataProvider('carburants')]
    public function testCarburant(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::carburant($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function carburants(): iterable
    {
        yield 'diesel' => ['Diesel', 'diesel'];
        yield 'gasoil' => ['Gasoil', 'diesel'];
        yield 'essence' => ['Essence', 'essence'];
        yield 'hybride' => ['Hybride', 'hybride'];
        yield 'électrique' => ['Électrique', 'electrique'];
        yield 'inconnu' => ['vapeur', null];
    }

    #[DataProvider('boites')]
    public function testBoite(?string $entree, ?string $attendu): void
    {
        self::assertSame($attendu, Normalisation::boite($entree));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function boites(): iterable
    {
        yield 'manuelle' => ['Manuelle', 'manuel'];
        yield 'manuel' => ['manuel', 'manuel'];
        yield 'automatique' => ['Automatique', 'auto'];
        yield 'auto' => ['auto', 'auto'];
        yield 'inconnue' => ['séquentielle', null];
    }

    public function testDateAccepteLesFormatsDateEtDatetimeIso(): void
    {
        self::assertSame('2026-12-20', Normalisation::date('2026-12-20')?->format('Y-m-d'));
        self::assertSame('2026-12-20', Normalisation::date('2026-12-20T10:00')?->format('Y-m-d'));
        self::assertSame('2026-12-20', Normalisation::date(' 2026-12-20T23:59:59 ') ?->format('Y-m-d'));
        self::assertSame('00:00:00', Normalisation::date('2026-12-20T10:00')?->format('H:i:s'));
    }

    #[DataProvider('datesInvalides')]
    public function testDateRefuseLesFormatsInvalides(?string $entree): void
    {
        self::assertNull(Normalisation::date($entree));
    }

    /**
     * @return iterable<string, array{0: ?string}>
     */
    public static function datesInvalides(): iterable
    {
        yield 'vide' => [''];
        yield 'null' => [null];
        yield 'jour inexistant' => ['2026-02-31'];
        yield 'mois inexistant' => ['2026-13-01'];
        yield 'format français' => ['20/12/2026'];
        yield 'texte' => ['demain'];
    }

    public function testListeTextes(): void
    {
        self::assertSame([], Normalisation::listeTextes(null));
        self::assertSame([], Normalisation::listeTextes(''));
        self::assertSame(['GPS', 'Siège bébé'], Normalisation::listeTextes('GPS, Siège bébé, GPS'));
        self::assertSame(['A', 'B', '42'], Normalisation::listeTextes([' A ', 'B', 'A', '', 42]));
        self::assertSame(['42'], Normalisation::listeTextes([42]));
    }
}
