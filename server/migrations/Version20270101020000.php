<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Старт DayZ отдельно от нажатия «Играть»; одноразовый токен сайт → лаунчер';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE dayz_start_event (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, created_at DATETIME NOT NULL, launcher_id VARCHAR(36) NOT NULL, version VARCHAR(20) NOT NULL, server_id VARCHAR(20) NOT NULL, server_name VARCHAR(255) NOT NULL, server_address VARCHAR(64) NOT NULL, event_id VARCHAR(64) DEFAULT NULL)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_DAYZ_START_EVENT_ID ON dayz_start_event (event_id)');
        $this->addSql('CREATE INDEX IDX_DAYZ_START_CREATED ON dayz_start_event (created_at)');
        $this->addSql('CREATE TABLE launcher_link (token_hash VARCHAR(64) NOT NULL, visitor_id VARCHAR(32) DEFAULT NULL, source VARCHAR(32) NOT NULL, landing_path VARCHAR(512) NOT NULL, server_slug VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, consumed_at DATETIME DEFAULT NULL, launcher_id VARCHAR(36) DEFAULT NULL, PRIMARY KEY(token_hash))');
        $this->addSql('CREATE INDEX IDX_LAUNCHER_LINK_LAUNCHER ON launcher_link (launcher_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE dayz_start_event');
        $this->addSql('DROP TABLE launcher_link');
    }
}
