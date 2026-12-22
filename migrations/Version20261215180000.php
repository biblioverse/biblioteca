<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Thema subject codes (imported by thema:import), and the Thema classification of books';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE thema_code (code VARCHAR(16) NOT NULL, parent VARCHAR(16) DEFAULT NULL, label_en LONGTEXT NOT NULL, label_fr LONGTEXT NOT NULL, notes_en LONGTEXT NOT NULL, INDEX IDX_THEMA_PARENT (parent), PRIMARY KEY (code)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE book ADD thema JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE thema_code');
        $this->addSql('ALTER TABLE book DROP thema');
    }
}
