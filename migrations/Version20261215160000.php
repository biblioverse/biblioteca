<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Author spellings remembered by merges, and names marked as different people';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE author_alias (id INT AUTO_INCREMENT NOT NULL, alias VARCHAR(255) NOT NULL, alias_key VARCHAR(255) NOT NULL, canonical VARCHAR(255) NOT NULL, created DATETIME NOT NULL, UNIQUE INDEX UNIQ_AUTHOR_ALIAS_KEY (alias_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE author_duplicate_dismissal (id INT AUTO_INCREMENT NOT NULL, names_key VARCHAR(64) NOT NULL, names JSON NOT NULL, created DATETIME NOT NULL, UNIQUE INDEX UNIQ_AUTHOR_DISMISSAL_KEY (names_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE author_alias');
        $this->addSql('DROP TABLE author_duplicate_dismissal');
    }
}
