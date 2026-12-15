<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Thema codes given to the books of a tag';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE thema_tag_mapping (id INT AUTO_INCREMENT NOT NULL, tag_key VARCHAR(255) NOT NULL, tag VARCHAR(255) NOT NULL, codes JSON NOT NULL, remove_tag TINYINT(1) NOT NULL, UNIQUE INDEX UNIQ_THEMA_TAG_KEY (tag_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE thema_tag_mapping');
    }
}
