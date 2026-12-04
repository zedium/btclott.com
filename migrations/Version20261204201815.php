<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204201815 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE packages ADD draw_id BIGINT NOT NULL');
        $this->addSql('ALTER TABLE packages ADD CONSTRAINT FK_9BB5C0A76FC5C1B8 FOREIGN KEY (draw_id) REFERENCES draws (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_9BB5C0A76FC5C1B8 ON packages (draw_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE packages DROP FOREIGN KEY FK_9BB5C0A76FC5C1B8');
        $this->addSql('DROP INDEX IDX_9BB5C0A76FC5C1B8 ON packages');
        $this->addSql('ALTER TABLE packages DROP draw_id');
    }
}
