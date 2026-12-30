<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Libraries: the books there are go to a first one, on public/books with the naming formats of the .env file.
 */
final class Version20261227210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Libraries: several folders or buckets of books, and the ones a user may see';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE library (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, type VARCHAR(20) NOT NULL, path VARCHAR(255) NOT NULL, endpoint VARCHAR(255) DEFAULT NULL, region VARCHAR(60) DEFAULT NULL, bucket VARCHAR(255) DEFAULT NULL, access_key VARCHAR(255) DEFAULT NULL, secret_key LONGTEXT DEFAULT NULL, path_style TINYINT(1) DEFAULT 1 NOT NULL, folder_format VARCHAR(255) DEFAULT NULL, file_format VARCHAR(255) DEFAULT NULL, serie_folder_format VARCHAR(255) DEFAULT NULL, serie_file_format VARCHAR(255) DEFAULT NULL, relocation TINYINT(1) DEFAULT 1 NOT NULL, default_library TINYINT(1) DEFAULT 0 NOT NULL, UNIQUE INDEX UNIQ_A18098BC5E237E06 (name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql("INSERT INTO library (name, type, path, default_library) VALUES ('Books', 'local', '', 1)");
        $this->addSql('ALTER TABLE book ADD library_id INT DEFAULT NULL, ADD file_size BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE book ADD CONSTRAINT FK_CBE5A331FE2541D7 FOREIGN KEY (library_id) REFERENCES library (id)');
        $this->addSql('CREATE INDEX IDX_CBE5A331FE2541D7 ON book (library_id)');
        // "updated" stays the same: the Kobo devices do not sync every book again
        $this->addSql('UPDATE book SET library_id = (SELECT id FROM library WHERE default_library = 1)');
        $this->addSql('ALTER TABLE `user` ADD allowed_libraries JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP allowed_libraries');
        $this->addSql('ALTER TABLE book DROP FOREIGN KEY FK_CBE5A331FE2541D7');
        $this->addSql('DROP INDEX IDX_CBE5A331FE2541D7 ON book');
        $this->addSql('ALTER TABLE book DROP library_id, DROP file_size');
        $this->addSql('DROP TABLE library');
    }
}
