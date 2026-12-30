<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missing books: the volumes to find to complete the series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE missing_book (id INT AUTO_INCREMENT NOT NULL, serie VARCHAR(255) NOT NULL, serie_index DOUBLE PRECISION NOT NULL, title VARCHAR(255) NOT NULL, authors JSON NOT NULL, isbn VARCHAR(13) DEFAULT NULL, publisher VARCHAR(255) DEFAULT NULL, year INT DEFAULT NULL, note LONGTEXT DEFAULT NULL, created DATETIME NOT NULL, UNIQUE INDEX UNIQ_MISSING_BOOK_VOLUME (serie, serie_index), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE missing_book');
    }
}
