<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Additive migration: adds the columns needed by the admin/employee dashboards
 * (account activation, category name/caution, brand country, vehicle caution &
 * maintenance info, caution/penalty status & notes, reservation check-in/out details).
 *
 * Only adds columns and backfills the existing rows; never touches indexes or
 * constraints that Doctrine cannot map (e.g. pas_de_chevauchement_reservations).
 */
final class Version20261220090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Champs de gestion des tableaux de bord (comptes, catégories, véhicules, cautions, pénalités, réservations).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateurs ADD COLUMN IF NOT EXISTS actif BOOLEAN NOT NULL DEFAULT TRUE');

        $this->addSql("ALTER TABLE categories ADD COLUMN IF NOT EXISTS nom VARCHAR(100) NOT NULL DEFAULT ''");
        $this->addSql('ALTER TABLE categories ADD COLUMN IF NOT EXISTS caution NUMERIC(10,2) NOT NULL DEFAULT 3000');
        $this->addSql(<<<'SQL'
            UPDATE categories SET
                nom = CASE id::text
                    WHEN '85b8df2b-503e-4eaf-8728-91900caefd8f' THEN 'Citadine'
                    WHEN '03da513e-d57b-4129-a217-d87d1a4c8e42' THEN 'Compacte'
                    WHEN '096cc799-1ae5-47ad-bb0e-6e15760287c6' THEN 'Berline'
                    WHEN '4b2bb26a-b41a-412b-88e1-9602989f6104' THEN 'SUV'
                    ELSE COALESCE(NULLIF(nom, ''), 'Catégorie ' || LEFT(id::text, 4))
                END,
                caution = CASE id::text
                    WHEN '85b8df2b-503e-4eaf-8728-91900caefd8f' THEN 3000
                    WHEN '03da513e-d57b-4129-a217-d87d1a4c8e42' THEN 4000
                    WHEN '096cc799-1ae5-47ad-bb0e-6e15760287c6' THEN 5000
                    WHEN '4b2bb26a-b41a-412b-88e1-9602989f6104' THEN 6000
                    ELSE caution
                END,
                description = COALESCE(description, CASE id::text
                    WHEN '85b8df2b-503e-4eaf-8728-91900caefd8f' THEN 'Petite, économique et facile à garer en ville.'
                    WHEN '03da513e-d57b-4129-a217-d87d1a4c8e42' THEN 'Polyvalente, confortable sur route et en ville.'
                    WHEN '096cc799-1ae5-47ad-bb0e-6e15760287c6' THEN 'Grand coffre et confort pour les longs trajets.'
                    WHEN '4b2bb26a-b41a-412b-88e1-9602989f6104' THEN 'Position surélevée, idéale pour la montagne et les pistes.'
                    ELSE NULL
                END)
            WHERE nom = ''
               OR description IS NULL
               OR id::text IN (
                    '85b8df2b-503e-4eaf-8728-91900caefd8f',
                    '03da513e-d57b-4129-a217-d87d1a4c8e42',
                    '096cc799-1ae5-47ad-bb0e-6e15760287c6',
                    '4b2bb26a-b41a-412b-88e1-9602989f6104'
               )
        SQL);

        $this->addSql("ALTER TABLE marques ADD COLUMN IF NOT EXISTS pays VARCHAR(100) NOT NULL DEFAULT ''");
        $this->addSql(<<<'SQL'
            UPDATE marques SET pays = CASE LOWER(nom)
                WHEN 'renault' THEN 'France'
                WHEN 'peugeot' THEN 'France'
                WHEN 'volkswagen' THEN 'Allemagne'
                WHEN 'hyundai' THEN 'Corée du Sud'
                WHEN 'dacia' THEN 'Roumanie'
                WHEN 'cupra' THEN 'Espagne'
                ELSE COALESCE(NULLIF(pays, ''), 'Inconnu')
            END
            WHERE pays = ''
        SQL);

        $this->addSql('ALTER TABLE vehicules ADD COLUMN IF NOT EXISTS caution NUMERIC(10,2) NOT NULL DEFAULT 3000');
        $this->addSql('ALTER TABLE vehicules ADD COLUMN IF NOT EXISTS prochaine_vidange INTEGER');
        $this->addSql("ALTER TABLE vehicules ADD COLUMN IF NOT EXISTS besoins_techniques JSON NOT NULL DEFAULT '[]'");
        $this->addSql(<<<'SQL'
            UPDATE vehicules v
            SET caution = COALESCE(c.caution, v.caution)
            FROM categories c
            WHERE v.categorie_id = c.id
        SQL);
        $this->addSql('UPDATE vehicules SET prochaine_vidange = kilometrage + 10000 WHERE prochaine_vidange IS NULL');

        $this->addSql('ALTER TABLE cautions ADD COLUMN IF NOT EXISTS note TEXT');

        $this->addSql("ALTER TABLE penalites ADD COLUMN IF NOT EXISTS statut VARCHAR(20) NOT NULL DEFAULT 'a_payer'");
        $this->addSql('ALTER TABLE penalites ADD COLUMN IF NOT EXISTS taux NUMERIC(5,2) NOT NULL DEFAULT 1.50');
        $this->addSql('ALTER TABLE penalites ADD COLUMN IF NOT EXISTS note TEXT');

        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS lieu TEXT');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS motif_refus TEXT');
        $this->addSql("ALTER TABLE reservations ADD COLUMN IF NOT EXISTS options JSON NOT NULL DEFAULT '[]'");
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS depart_km INTEGER');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS depart_carburant VARCHAR(20)');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS depart_controles JSON');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS depart_remarques TEXT');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS retour_km INTEGER');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS retour_carburant VARCHAR(20)');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS retour_etat VARCHAR(30)');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS frais_supplementaires NUMERIC(10,2) NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS note INTEGER');

        $this->addSql("INSERT INTO types_carburant (id, code, libelle) VALUES (gen_random_uuid(), 'electrique', 'Électrique') ON CONFLICT (code) DO NOTHING");

        $this->addSql('CREATE INDEX IF NOT EXISTS idx_reservations_statut_dates ON reservations (statut, date_debut, date_fin_prevue)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_notifications_utilisateur_lue ON notifications (utilisateur_id, lue)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_notifications_utilisateur_lue');
        $this->addSql('DROP INDEX IF EXISTS idx_reservations_statut_dates');
        $this->addSql('DELETE FROM types_carburant WHERE code = \'electrique\'');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS note');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS frais_supplementaires');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS retour_etat');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS retour_carburant');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS retour_km');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS depart_remarques');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS depart_controles');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS depart_carburant');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS depart_km');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS options');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS motif_refus');
        $this->addSql('ALTER TABLE reservations DROP COLUMN IF EXISTS lieu');
        $this->addSql('ALTER TABLE penalites DROP COLUMN IF EXISTS note');
        $this->addSql('ALTER TABLE penalites DROP COLUMN IF EXISTS taux');
        $this->addSql('ALTER TABLE penalites DROP COLUMN IF EXISTS statut');
        $this->addSql('ALTER TABLE cautions DROP COLUMN IF EXISTS note');
        $this->addSql('ALTER TABLE vehicules DROP COLUMN IF EXISTS besoins_techniques');
        $this->addSql('ALTER TABLE vehicules DROP COLUMN IF EXISTS prochaine_vidange');
        $this->addSql('ALTER TABLE vehicules DROP COLUMN IF EXISTS caution');
        $this->addSql('ALTER TABLE marques DROP COLUMN IF EXISTS pays');
        $this->addSql('ALTER TABLE categories DROP COLUMN IF EXISTS caution');
        $this->addSql('ALTER TABLE categories DROP COLUMN IF EXISTS nom');
        $this->addSql('ALTER TABLE utilisateurs DROP COLUMN IF EXISTS actif');
    }
}
