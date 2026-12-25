<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Étend les contraintes CHECK pour accepter :
 * - le statut de caution « encaissee » utilisé par le tableau de bord admin ;
 * - le carburant « electrique » proposé par le formulaire véhicule.
 */
final class Version20261220091000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Autorise le statut de caution encaissee et le carburant electrique.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cautions DROP CONSTRAINT IF EXISTS cautions_statut_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE cautions
            ADD CONSTRAINT cautions_statut_check
            CHECK (statut IN ('en_attente', 'encaissee', 'retenue', 'restituee'))
        SQL);

        $this->addSql('ALTER TABLE vehicules DROP CONSTRAINT IF EXISTS vehicules_type_carburant_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE vehicules
            ADD CONSTRAINT vehicules_type_carburant_check
            CHECK (type_carburant IN ('diesel', 'essence', 'hybride', 'electrique'))
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE vehicules DROP CONSTRAINT IF EXISTS vehicules_type_carburant_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE vehicules
            ADD CONSTRAINT vehicules_type_carburant_check
            CHECK (type_carburant IN ('diesel', 'essence', 'hybride'))
        SQL);

        $this->addSql('ALTER TABLE cautions DROP CONSTRAINT IF EXISTS cautions_statut_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE cautions
            ADD CONSTRAINT cautions_statut_check
            CHECK (statut IN ('en_attente', 'retenue', 'restituee'))
        SQL);
    }
}
