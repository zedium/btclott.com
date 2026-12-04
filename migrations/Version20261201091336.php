<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201091336 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE draws (id BIGINT AUTO_INCREMENT NOT NULL, slug VARCHAR(120) NOT NULL, title VARCHAR(150) NOT NULL, description LONGTEXT DEFAULT NULL, prize_btc NUMERIC(18, 8) NOT NULL, btc_usdt_rate NUMERIC(20, 8) DEFAULT NULL, price_updated_at DATETIME DEFAULT NULL, price_source VARCHAR(50) DEFAULT NULL, target_multiplier NUMERIC(5, 4) DEFAULT \'1.2000\' NOT NULL, target_usdt NUMERIC(31, 8) DEFAULT NULL, final_btc_usdt_rate NUMERIC(20, 8) DEFAULT NULL, final_target_usdt NUMERIC(31, 8) DEFAULT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, started_at DATETIME DEFAULT NULL, stopped_at DATETIME DEFAULT NULL, completed_at DATETIME DEFAULT NULL, cancelled_at DATETIME DEFAULT NULL, winning_ticket_id BIGINT DEFAULT NULL, UNIQUE INDEX UNIQ_8BC120276E042541 (winning_ticket_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE orders (id BIGINT AUTO_INCREMENT NOT NULL, public_id VARCHAR(32) NOT NULL, payout_address VARCHAR(120) NOT NULL, ticket_quantity INT NOT NULL, amount_usdt NUMERIC(24, 8) NOT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, paid_at DATETIME DEFAULT NULL, expires_at DATETIME NOT NULL, draw_id BIGINT NOT NULL, package_id BIGINT NOT NULL, INDEX IDX_E52FFDEE6FC5C1B8 (draw_id), INDEX IDX_E52FFDEEF44CABFF (package_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE packages (id BIGINT AUTO_INCREMENT NOT NULL, code VARCHAR(50) NOT NULL, name VARCHAR(100) NOT NULL, description LONGTEXT DEFAULT NULL, ticket_quantity INT NOT NULL, price_usdt NUMERIC(24, 8) NOT NULL, is_active TINYINT NOT NULL, is_featured TINYINT NOT NULL, sort_order INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payments (id BIGINT AUTO_INCREMENT NOT NULL, public_id VARCHAR(32) NOT NULL, provider VARCHAR(30) NOT NULL, provider_payment_id VARCHAR(100) DEFAULT NULL, provider_status VARCHAR(50) DEFAULT NULL, status VARCHAR(30) NOT NULL, price_currency VARCHAR(10) NOT NULL, price_amount NUMERIC(24, 8) NOT NULL, pay_currency VARCHAR(30) NOT NULL, network VARCHAR(20) NOT NULL, pay_amount NUMERIC(24, 8) DEFAULT NULL, actually_paid NUMERIC(24, 8) DEFAULT NULL, outcome_amount NUMERIC(24, 8) DEFAULT NULL, outcome_currency VARCHAR(30) DEFAULT NULL, pay_address VARCHAR(255) DEFAULT NULL, transaction_id VARCHAR(150) DEFAULT NULL, provider_data JSON DEFAULT NULL, last_webhook_payload JSON DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, expires_at DATETIME DEFAULT NULL, confirmed_at DATETIME DEFAULT NULL, finished_at DATETIME DEFAULT NULL, order_id BIGINT NOT NULL, INDEX IDX_65D29B328D9F6D38 (order_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tickets (id BIGINT AUTO_INCREMENT NOT NULL, ticket_number VARCHAR(20) NOT NULL, claim_token_hash VARCHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, claimed_at DATETIME DEFAULT NULL, draw_id BIGINT NOT NULL, order_id BIGINT NOT NULL, INDEX IDX_54469DF46FC5C1B8 (draw_id), INDEX IDX_54469DF48D9F6D38 (order_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE `user` (id INT AUTO_INCREMENT NOT NULL, email VARCHAR(180) NOT NULL, roles JSON NOT NULL, password VARCHAR(255) NOT NULL, is_email_verified TINYINT NOT NULL, status INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, last_login_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_IDENTIFIER_EMAIL (email), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE draws ADD CONSTRAINT FK_8BC120276E042541 FOREIGN KEY (winning_ticket_id) REFERENCES tickets (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT FK_E52FFDEE6FC5C1B8 FOREIGN KEY (draw_id) REFERENCES draws (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT FK_E52FFDEEF44CABFF FOREIGN KEY (package_id) REFERENCES packages (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT FK_65D29B328D9F6D38 FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE tickets ADD CONSTRAINT FK_54469DF46FC5C1B8 FOREIGN KEY (draw_id) REFERENCES draws (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE tickets ADD CONSTRAINT FK_54469DF48D9F6D38 FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE draws DROP FOREIGN KEY FK_8BC120276E042541');
        $this->addSql('ALTER TABLE orders DROP FOREIGN KEY FK_E52FFDEE6FC5C1B8');
        $this->addSql('ALTER TABLE orders DROP FOREIGN KEY FK_E52FFDEEF44CABFF');
        $this->addSql('ALTER TABLE payments DROP FOREIGN KEY FK_65D29B328D9F6D38');
        $this->addSql('ALTER TABLE tickets DROP FOREIGN KEY FK_54469DF46FC5C1B8');
        $this->addSql('ALTER TABLE tickets DROP FOREIGN KEY FK_54469DF48D9F6D38');
        $this->addSql('DROP TABLE draws');
        $this->addSql('DROP TABLE orders');
        $this->addSql('DROP TABLE packages');
        $this->addSql('DROP TABLE payments');
        $this->addSql('DROP TABLE tickets');
        $this->addSql('DROP TABLE `user`');
    }
}
