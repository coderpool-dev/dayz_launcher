<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Сессии лаунчера и поминутный онлайн';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE launcher_session (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, launcher_id VARCHAR(36) NOT NULL, started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, ended_at DATETIME DEFAULT NULL)');
        $this->addSql('CREATE INDEX IDX_8EAA86F52724B9091C3D1565 ON launcher_session (launcher_id, ended_at)');
        $this->addSql('CREATE INDEX IDX_8EAA86F5B81C492AD46F4E3 ON launcher_session (last_seen_at, started_at)');
        $this->addSql('CREATE TABLE online_minute (minute VARCHAR(19) NOT NULL, users INTEGER NOT NULL, search_users INTEGER NOT NULL, PRIMARY KEY(minute))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE online_minute');
        $this->addSql('DROP TABLE launcher_session');
    }
}
