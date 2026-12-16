<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tag kinds and nested tags';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tag_kind (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(60) NOT NULL, position INT NOT NULL, required TINYINT(1) NOT NULL, single TINYINT(1) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE tag (id INT AUTO_INCREMENT NOT NULL, kind_id INT DEFAULT NULL, parent_id INT DEFAULT NULL, name VARCHAR(255) NOT NULL, name_key VARCHAR(255) NOT NULL, INDEX IDX_389B78330602CA9 (kind_id), INDEX IDX_389B783727ACA70 (parent_id), UNIQUE INDEX UNIQ_TAG_NAME_KEY (name_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE tag ADD CONSTRAINT FK_389B78330602CA9 FOREIGN KEY (kind_id) REFERENCES tag_kind (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE tag ADD CONSTRAINT FK_389B783727ACA70 FOREIGN KEY (parent_id) REFERENCES tag (id) ON DELETE SET NULL');
        // A start: rename, remove or add kinds on Librarian > Tags
        $this->addSql("INSERT INTO tag_kind (name, position, required, single) VALUES ('Genre', 0, 1, 0), ('Place', 1, 0, 0), ('Audience', 2, 0, 1)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tag DROP FOREIGN KEY FK_389B78330602CA9');
        $this->addSql('ALTER TABLE tag DROP FOREIGN KEY FK_389B783727ACA70');
        $this->addSql('DROP TABLE tag');
        $this->addSql('DROP TABLE tag_kind');
    }
}
