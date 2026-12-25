<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\BoiteVitesse;
use App\Entity\Caution;
use App\Entity\Categorie;
use App\Entity\Marque;
use App\Entity\Penalite;
use App\Entity\Reservation;
use App\Entity\TypeCarburant;
use App\Entity\Utilisateur;
use App\Entity\Vehicule;
use App\Repository\ParametreRepository;
use App\Service\Serialiseur;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class SerialiseurTest extends TestCase
{
    private ParametreRepository&MockObject $parametres;
    private Serialiseur $serialiseur;

    protected function setUp(): void
    {
        $this->parametres = $this->createMock(ParametreRepository::class);
        $this->serialiseur = new Serialiseur($this->parametres);
    }

    public function testTauxPenaliteParDefautSiAucunParametre(): void
    {
        $this->parametres->method('find')->willReturn(null);

        self::assertSame(1.5, $this->serialiseur->tauxPenalite());
    }

    public function testReservationClientRespecteLeContratDeLEcranClient(): void
    {
        [$reservation, $vehicule] = $this->reservationComplete();

        $resultat = $this->serialiseur->reservationClient($reservation, 1.75);

        self::assertSame($reservation->getId()?->toRfc4122(), $resultat['id']);
        self::assertSame('R-' . strtoupper(substr((string) $reservation->getId()?->toRfc4122(), 0, 8)), $resultat['dossier']);
        self::assertSame('en_cours', $resultat['statut']);
        self::assertSame('encours', $resultat['statut_compact']);
        self::assertSame('En location', $resultat['statut_label']);
        self::assertSame('2026-12-20', $resultat['date_debut']);
        self::assertSame('2026-12-23', $resultat['date_fin_prevue']);
        self::assertSame(3, $resultat['nombre_jours']);
        self::assertSame(1050.0, $resultat['montant']);
        self::assertSame('Casablanca', $resultat['lieu']);
        self::assertSame(['GPS', 'Siège bébé'], $resultat['options']);
        self::assertSame($vehicule->getId()?->toRfc4122(), $resultat['vehicule_id']);

        self::assertIsArray($resultat['vehicule']);
        self::assertSame('Clio', $resultat['vehicule']['modele']);
        self::assertSame('Renault', $resultat['vehicule']['marque']);
        self::assertSame('Citadine', $resultat['vehicule']['categorie']);

        self::assertIsArray($resultat['penalite']);
        self::assertSame(2, $resultat['penalite']['retard']);
        self::assertSame(2, $resultat['penalite']['jours_retard']);
        self::assertSame(1225.0, $resultat['penalite']['montant']);
        self::assertSame(1.75, $resultat['penalite']['taux']);
        self::assertFalse($resultat['penalite']['estimee']);
        self::assertSame('À payer', $resultat['penalite']['statut']);
        self::assertSame('a_payer', $resultat['penalite']['statut_code']);

        self::assertIsArray($resultat['caution']);
        self::assertSame(4500.0, $resultat['caution']['montant']);
        self::assertSame('Encaissée', $resultat['caution']['statut']);
    }

    public function testReservationClientEstimeLaPenalitePourUneLocationEnCoursEnRetard(): void
    {
        $vehicule = $this->vehicule();
        $reservation = (new Reservation())
            ->setUtilisateur($this->client())
            ->setVehicule($vehicule)
            ->setDateDebut((new \DateTimeImmutable('today'))->modify('-5 days'))
            ->setDateFinPrevue((new \DateTimeImmutable('today'))->modify('-1 day'))
            ->setStatut(Reservation::STATUT_EN_COURS)
            ->setPrixJour('350.00')
            ->setCreatedAt(new \DateTimeImmutable('today'));

        $resultat = $this->serialiseur->reservationClient($reservation, 1.75);

        self::assertIsArray($resultat['penalite']);
        self::assertTrue($resultat['penalite']['estimee']);
        self::assertSame(1, $resultat['penalite']['retard']);
        self::assertSame(612.5, $resultat['penalite']['montant']);
        self::assertSame(1.75, $resultat['penalite']['taux']);
        self::assertSame('À payer', $resultat['penalite']['statut']);
    }

    public function testReservationClientSansRetardNiPenalite(): void
    {
        $reservation = (new Reservation())
            ->setUtilisateur($this->client())
            ->setVehicule($this->vehicule())
            ->setDateDebut(new \DateTimeImmutable('today'))
            ->setDateFinPrevue((new \DateTimeImmutable('today'))->modify('+2 days'))
            ->setStatut(Reservation::STATUT_EN_ATTENTE)
            ->setPrixJour('350.00');

        $resultat = $this->serialiseur->reservationClient($reservation, 1.5);

        self::assertSame('en_attente', $resultat['statut']);
        self::assertSame('enattente', $resultat['statut_compact']);
        self::assertSame(2, $resultat['nombre_jours']);
        self::assertNull($resultat['penalite']);
        self::assertNull($resultat['caution']);
    }

    public function testReservationGestionExposeLesChampsDesDashboards(): void
    {
        [$reservation, $vehicule] = $this->reservationComplete();
        $reservation
            ->setDepartKm(12000)
            ->setDepartCarburant('100%')
            ->setDepartControles(['Pneus OK'])
            ->setDepartRemarques('RAS')
            ->setRetourKm(12500)
            ->setRetourCarburant('75%')
            ->setRetourEtat('Bon')
            ->setFraisSupplementaires('50.00');

        $resultat = $this->serialiseur->reservationGestion($reservation);

        self::assertSame('Sara Client', $resultat['client']);
        self::assertSame($reservation->getUtilisateur()?->getId()?->toRfc4122(), $resultat['client_id']);
        self::assertSame('+212600000000', $resultat['tel']);
        self::assertSame($vehicule->getId()?->toRfc4122(), $resultat['vehicule']);
        self::assertSame($vehicule->getId()?->toRfc4122(), $resultat['vehiculeId']);
        self::assertSame($vehicule->getId()?->toRfc4122(), $resultat['vehicule_id']);
        self::assertSame('Clio', $resultat['vehicule_modele']);
        self::assertSame('123-A-1', $resultat['vehicule_matricule']);
        self::assertSame('2026-12-20', $resultat['debut']);
        self::assertSame('2026-12-23', $resultat['fin']);
        self::assertSame('encours', $resultat['statut']);
        self::assertSame('en_cours', $resultat['statut_code']);
        self::assertSame('En location', $resultat['statut_label']);
        self::assertSame(12000, $resultat['depart']['km']);
        self::assertSame('100%', $resultat['depart']['carburant']);
        self::assertSame(['Pneus OK'], $resultat['depart']['controles']);
        self::assertSame(12500, $resultat['retour']['km']);
        self::assertSame('Bon', $resultat['retour']['etat']);
        self::assertSame(50.0, $resultat['frais']);
        self::assertSame(50.0, $resultat['frais_supplementaires']);
        self::assertSame(2, $resultat['penalite']['joursRetard']);
        self::assertSame(1225.0, $resultat['penalite']['montant']);
        self::assertSame('Encaissée', $resultat['caution']['statut']);
        self::assertSame($vehicule->getId()?->toRfc4122(), $resultat['vehicule_details']['id']);
    }

    public function testVehiculeGestionExposeLibellesCodesAlertesEtAlias(): void
    {
        $vehicule = $this->vehicule();

        $resultat = $this->serialiseur->vehiculeGestion($vehicule, 4);

        self::assertSame('Clio', $resultat['nom']);
        self::assertSame('123-A-1', $resultat['plaque']);
        self::assertSame('Disponible', $resultat['etat']);
        self::assertSame('disponible', $resultat['etat_code']);
        self::assertSame(10000, $resultat['km']);
        self::assertSame(10000, $resultat['kilometrage']);
        self::assertSame(10450, $resultat['vidange']);
        self::assertSame(10450, $resultat['prochaine_vidange']);
        self::assertSame(['Plaquettes usées'], $resultat['tech']);
        self::assertSame(['Plaquettes usées'], $resultat['besoins_techniques']);
        self::assertSame('Essence', $resultat['type_carburant']);
        self::assertSame('essence', $resultat['type_carburant_code']);
        self::assertSame('Manuelle', $resultat['boite_vitesse']);
        self::assertSame('manuel', $resultat['boite_vitesse_code']);
        self::assertSame('Citadine', $resultat['categorie']);
        self::assertSame('Renault', $resultat['marque']);
        self::assertSame(4, $resultat['locations']);
        self::assertCount(2, $resultat['alertes']);

        $types = array_column($resultat['alertes'], 'type');
        self::assertContains('vidange', $types);
        self::assertContains('tech', $types);
    }

    public function testAlertesVidangeDepassee(): void
    {
        $vehicule = $this->vehicule()
            ->setKilometrage(11000)
            ->setProchaineVidange(10000)
            ->setBesoinsTechniques([]);

        $alertes = $this->serialiseur->alertesVehicule($vehicule);

        self::assertCount(1, $alertes);
        self::assertSame(['type' => 'vidange', 'texte' => 'Vidange requise : dépassement de 1000 km'], $alertes[0]);
    }

    public function testUtilisateurAuthEtGestion(): void
    {
        $client = $this->client();

        $auth = $this->serialiseur->utilisateurAuth($client);
        self::assertSame('client', $auth['role']);
        self::assertContains('ROLE_CLIENT', $auth['roles']);
        self::assertTrue($auth['actif']);
        self::assertSame('+212600000000', $auth['telephone']);

        $gestion = $this->serialiseur->utilisateurGestion($client);
        self::assertSame('Client', $gestion['role']);
        self::assertSame('client', $gestion['role_code']);
        self::assertSame('Actif', $gestion['statut']);
        self::assertTrue($gestion['actif']);
        self::assertSame('+212600000000', $gestion['tel']);
        self::assertSame('2026-12-01', $gestion['cree']);

        $admin = (new Utilisateur())
            ->setNom('Boss')
            ->setEmail('boss@example.test')
            ->setRole(Utilisateur::ROLE_ADMINISTRATEUR)
            ->setActif(false)
            ->setCreatedAt(new \DateTimeImmutable('2026-11-15'));

        $adminGestion = $this->serialiseur->utilisateurGestion($admin);
        self::assertSame('Administrateur', $adminGestion['role']);
        self::assertSame('administrateur', $adminGestion['role_code']);
        self::assertSame('Inactif', $adminGestion['statut']);
        self::assertFalse($adminGestion['actif']);
    }

    public function testCautionEtPenaliteGestion(): void
    {
        [$reservation, $vehicule] = $this->reservationComplete();
        $caution = $reservation->getCaution();
        $penalite = $reservation->getPenalite();
        self::assertNotNull($caution);
        self::assertNotNull($penalite);
        $attenduDossier = 'R-' . strtoupper(substr((string) $reservation->getId()?->toRfc4122(), 0, 8));

        $cautionGestion = $this->serialiseur->cautionGestion($caution);
        self::assertSame($attenduDossier, $cautionGestion['dossier']);
        self::assertSame($reservation->getId()?->toRfc4122(), $cautionGestion['reservation_id']);
        self::assertSame('Sara Client', $cautionGestion['client']);
        self::assertSame($vehicule->getId()?->toRfc4122(), $cautionGestion['vehiculeId']);
        self::assertSame(4500.0, $cautionGestion['montant']);
        self::assertSame('Encaissée', $cautionGestion['statut']);
        self::assertSame('encaissee', $cautionGestion['statut_code']);
        self::assertSame('2026-12-20', $cautionGestion['date']);
        self::assertSame('CB', $cautionGestion['note']);

        $penaliteGestion = $this->serialiseur->penaliteGestion($penalite);
        self::assertSame($attenduDossier, $penaliteGestion['dossier']);
        self::assertSame(2, $penaliteGestion['joursRetard']);
        self::assertSame(2, $penaliteGestion['jours_retard']);
        self::assertSame(1.75, $penaliteGestion['taux']);
        self::assertSame(1225.0, $penaliteGestion['montant']);
        self::assertSame('À payer', $penaliteGestion['statut']);
        self::assertSame('a_payer', $penaliteGestion['statut_code']);
        self::assertSame('Retard constaté', $penaliteGestion['note']);
    }

    public function testFinancesEtTopVehicules(): void
    {
        [$reservation, $vehicule] = $this->reservationComplete();
        $debutMois = new \DateTimeImmutable('first day of this month');
        $reservation
            ->setDateDebut($debutMois)
            ->setDateFinPrevue($debutMois->modify('+3 days'))
            ->setStatut(Reservation::STATUT_TERMINEE);

        $penalite = $reservation->getPenalite();
        self::assertNotNull($penalite);

        $finances = $this->serialiseur->finances([$reservation], [$penalite], 12);
        self::assertCount(12, $finances);
        $moisCourant = end($finances);
        self::assertSame($debutMois->format('Y-m'), $moisCourant['mois_cle']);
        self::assertSame(1, $moisCourant['locations']);
        self::assertSame(1050.0, $moisCourant['revenus']);
        self::assertSame(1225.0, $moisCourant['penalites']);

        $autre = (new Vehicule())
            ->setModele('Duster')
            ->setMatricule('456-B-2')
            ->setPrixJour('500.00');
        $this->attribuerId($autre, Uuid::v7());
        $top = $this->serialiseur->topVehicules([$autre, $vehicule], [$reservation]);
        self::assertCount(2, $top);
        self::assertSame('Clio', $top[0]['modele']);
        self::assertSame(1, $top[0]['locations']);
        self::assertSame('Renault', $top[0]['marque']);
        self::assertSame(0, $top[1]['locations']);
    }

    /**
     * @return array{0: Reservation, 1: Vehicule}
     */
    private function reservationComplete(): array
    {
        $vehicule = $this->vehicule();
        $client = $this->client();
        $reservation = (new Reservation())
            ->setUtilisateur($client)
            ->setVehicule($vehicule)
            ->setDateDebut(new \DateTimeImmutable('2026-12-20'))
            ->setDateFinPrevue(new \DateTimeImmutable('2026-12-23'))
            ->setStatut(Reservation::STATUT_EN_COURS)
            ->setPrixJour('350.00')
            ->setLieu('Casablanca')
            ->setOptions(['GPS', 'Siège bébé'])
            ->setCreatedAt(new \DateTimeImmutable('2026-12-18'));
        $this->attribuerId($reservation, Uuid::v7());
        $this->attribuerId($client, Uuid::v7());
        $this->attribuerId($vehicule, Uuid::v7());

        $caution = (new Caution())
            ->setReservation($reservation)
            ->setMontant('4500.00')
            ->setStatut(Caution::STATUT_ENCAISSEE)
            ->setNote('CB')
            ->setCreatedAt(new \DateTimeImmutable('2026-12-20'));
        $this->attribuerId($caution, Uuid::v7());
        $reservation->setCaution($caution);

        $penalite = (new Penalite())
            ->setReservation($reservation)
            ->setJoursRetard(2)
            ->setTaux('1.75')
            ->setMontant('1225.00')
            ->setStatut(Penalite::STATUT_A_PAYER)
            ->setNote('Retard constaté')
            ->setCreatedAt(new \DateTimeImmutable('2026-12-24'));
        $this->attribuerId($penalite, Uuid::v7());
        $reservation->setPenalite($penalite);

        return [$reservation, $vehicule];
    }

    private function vehicule(): Vehicule
    {
        $marque = (new Marque())->setNom('Renault')->setPays('France');
        $categorie = (new Categorie())
            ->setNom('Citadine')
            ->setDescription('Petite ville')
            ->setCaution('3000.00');
        $carburant = (new TypeCarburant())->setCode('essence')->setLibelle('Essence');
        $boite = (new BoiteVitesse())->setCode('manuel')->setLibelle('Manuelle');

        return (new Vehicule())
            ->setModele('Clio')
            ->setMatricule('123-A-1')
            ->setPrixJour('350.00')
            ->setCaution('4500.00')
            ->setEtat('disponible')
            ->setKilometrage(10000)
            ->setProchaineVidange(10450)
            ->setBesoinsTechniques(['Plaquettes usées'])
            ->setTypeCarburant('essence')
            ->setBoiteVitesse('manuel')
            ->setMarque($marque)
            ->setCategorie($categorie)
            ->setTypeCarburantRef($carburant)
            ->setBoiteVitesseRef($boite)
            ->setImageUrl('https://example.test/clio.jpg')
            ->setDescription('Citadine fiable')
            ->setTypeVoiture('Berline')
            ->setCreatedAt(new \DateTimeImmutable('2026-01-10'));
    }

    private function client(): Utilisateur
    {
        return (new Utilisateur())
            ->setNom('Sara Client')
            ->setEmail('sara@example.test')
            ->setTelephone('+212600000000')
            ->setRole(Utilisateur::ROLE_CLIENT)
            ->setActif(true)
            ->setCreatedAt(new \DateTimeImmutable('2026-12-01'));
    }

    private function attribuerId(object $entite, Uuid $id): void
    {
        $propriete = new \ReflectionProperty($entite, 'id');
        $propriete->setValue($entite, $id);
    }
}
