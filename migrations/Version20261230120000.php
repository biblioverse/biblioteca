<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missing books: also standalone books, without series nor number';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE missing_book CHANGE serie serie VARCHAR(255) DEFAULT NULL, CHANGE serie_index serie_index DOUBLE PRECISION DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM missing_book WHERE serie IS NULL OR serie_index IS NULL');
        $this->addSql('ALTER TABLE missing_book CHANGE serie serie VARCHAR(255) NOT NULL, CHANGE serie_index serie_index DOUBLE PRECISION NOT NULL');
    }
}
