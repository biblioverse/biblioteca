<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212220915 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MCP tokens; remove the AI model settings and the suggestions';
    }

    public function up(Schema $schema): void
    {
        // MCP clients edit books directly: no more suggestions to review
        $this->addSql('DROP TABLE suggestion');
        // The AI features are replaced by an MCP server: MCP clients bring their own model
        $this->addSql('DROP TABLE IF EXISTS ai_model');
        $this->addSql("DELETE FROM instance_configuration WHERE name LIKE 'AI\\_%' OR name IN ('WIKIPEDIA_API_TOKEN', 'GENERIC_SYSTEM_PROMPT')");
        // May already exist on databases that ran an earlier MCP prototype
        if (!$schema->hasTable('mcp_token')) {
            $this->addSql('CREATE TABLE mcp_token (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, name VARCHAR(100) NOT NULL, token_hash VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, expires_at DATETIME DEFAULT NULL, INDEX IDX_MCP_TOKEN_USER (user_id), INDEX IDX_MCP_TOKEN_HASH (token_hash), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
            $this->addSql('ALTER TABLE mcp_token ADD CONSTRAINT FK_MCP_TOKEN_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE suggestion (id INT AUTO_INCREMENT NOT NULL, field VARCHAR(255) NOT NULL, suggestion LONGTEXT NOT NULL, date DATETIME NOT NULL, book_id INT NOT NULL, INDEX IDX_DD80F31B16A2B381 (book_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8');
        $this->addSql('ALTER TABLE suggestion ADD CONSTRAINT FK_DD80F31B16A2B381 FOREIGN KEY (book_id) REFERENCES book (id)');
        $this->addSql('DROP TABLE mcp_token');
        $this->addSql('CREATE TABLE ai_model (id INT AUTO_INCREMENT NOT NULL, type VARCHAR(255) DEFAULT NULL, model VARCHAR(255) DEFAULT NULL, token LONGTEXT DEFAULT NULL, url VARCHAR(255) DEFAULT NULL, system_prompt LONGTEXT DEFAULT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8 COLLATE `utf8_unicode_ci` ENGINE = InnoDB');
    }
}
