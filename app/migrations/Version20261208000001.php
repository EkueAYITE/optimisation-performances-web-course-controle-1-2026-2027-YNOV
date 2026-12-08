<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds indexes on foreign-key and sort/filter columns used by the /carousel query.
 */
final class Version20261208000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add indexes for galaxy status/sort/modele and modeles_files join columns';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_galaxy_status_sort ON galaxy (status, sort)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_galaxy_modele ON galaxy (modele)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_modeles_files_modeles_id ON modeles_files (modeles_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_modeles_files_directus_files_id ON modeles_files (directus_files_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_galaxy_status_sort');
        $this->addSql('DROP INDEX IF EXISTS idx_galaxy_modele');
        $this->addSql('DROP INDEX IF EXISTS idx_modeles_files_modeles_id');
        $this->addSql('DROP INDEX IF EXISTS idx_modeles_files_directus_files_id');
    }
}
