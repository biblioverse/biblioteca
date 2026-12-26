<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Kinds of sub-tags only: before, every kind was. The places keep their broad tags ("Europe") on books.
 */
final class Version20261217120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tag kinds of sub-tags only';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tag_kind ADD leaf_only TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql("UPDATE tag_kind SET leaf_only = 1 WHERE LOWER(name) <> 'place'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tag_kind DROP leaf_only');
    }
}
