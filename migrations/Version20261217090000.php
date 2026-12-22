<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Age categories become Audience tags, and the users' maximum age category becomes allowed tags (BookAccess).
 */
final class Version20261217090000 extends AbstractMigration
{
    /** Age category value => Audience tag */
    private const array AUDIENCES = [1 => 'All Ages', 2 => '10+', 3 => '13+', 4 => '16+', 5 => 'Adults'];

    #[\Override]
    public function getDescription(): string
    {
        return 'Replace the age categories with Audience tags and allowed tags';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD allowed_tags JSON DEFAULT NULL, ADD allowed_without_kind INT DEFAULT NULL');

        /** @var list<int> $used */
        $used = array_map(intval(...), $this->connection->fetchFirstColumn('SELECT DISTINCT age_category FROM book WHERE age_category IS NOT NULL'));
        /** @var list<int> $limits */
        $limits = array_map(intval(...), $this->connection->fetchFirstColumn('SELECT DISTINCT max_age_category FROM `user` WHERE max_age_category IS NOT NULL'));
        if ($used !== [] || $limits !== []) {
            $kind = $this->connection->fetchOne("SELECT id FROM tag_kind WHERE LOWER(name) = 'audience'");
            if ($kind === false) {
                $this->connection->executeStatement("INSERT INTO tag_kind (name, position, required, single) VALUES ('Audience', 99, 0, 1)");
                $kind = $this->connection->lastInsertId();
            }
            $kind = (int) $kind;

            // The Audience tags of the categories in use (a limit allows the categories up to it)
            $needed = $used;
            foreach ($limits as $limit) {
                $needed = [...$needed, ...range(1, min($limit, 5))];
            }
            foreach (array_unique($needed) as $category) {
                $name = self::AUDIENCES[$category] ?? null;
                if ($name === null) {
                    continue;
                }
                $this->addSql('INSERT INTO tag (name, name_key, kind_id) SELECT ?, ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM tag WHERE name_key = ?)', [$name, mb_strtolower($name), $kind, mb_strtolower($name)]);
                $this->addSql('UPDATE tag SET kind_id = ? WHERE name_key = ? AND kind_id IS NULL', [$kind, mb_strtolower($name)]);
            }

            // Books get the tag of their category
            foreach ($used as $category) {
                $name = self::AUDIENCES[$category] ?? null;
                if ($name !== null) {
                    $this->addSql("UPDATE book SET tags = JSON_ARRAY_APPEND(COALESCE(tags, '[]'), '$', ?) WHERE age_category = ? AND (tags IS NULL OR NOT JSON_CONTAINS(tags, JSON_QUOTE(?)))", [$name, $category, $name]);
                }
            }

            // Users see the categories up to their limit; books without a category were for everyone, they still see them
            foreach ($limits as $limit) {
                $allowed = array_values(array_intersect_key(self::AUDIENCES, array_flip(range(1, min($limit, 5)))));
                $this->addSql('UPDATE `user` SET allowed_tags = ?, allowed_without_kind = ? WHERE max_age_category = ?', [json_encode($allowed, JSON_THROW_ON_ERROR), $kind, $limit]);
            }
        }

        $this->addSql('ALTER TABLE book DROP age_category');
        $this->addSql('ALTER TABLE `user` DROP max_age_category');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        // The categories are not restored from the tags
        $this->addSql('ALTER TABLE book ADD age_category INT DEFAULT NULL');
        $this->addSql('ALTER TABLE `user` ADD max_age_category INT DEFAULT NULL, DROP allowed_tags, DROP allowed_without_kind');
    }
}
