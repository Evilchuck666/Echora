<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lyrics found on LRCLIB for tracks whose tags have none, and what scans looked up (docs/decisions/0025)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE track ADD downloaded_lyrics TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE track ADD downloaded_synced_lyrics TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE track ADD instrumental BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE track ADD lyrics_looked_up_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE library_scan ADD lyrics_downloaded INT DEFAULT NULL');
        $this->addSql('ALTER TABLE library_scan ADD lyrics_not_found INT DEFAULT NULL');
        $this->addSql('ALTER TABLE library_scan ADD lrclib_failure TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE library_scan DROP lrclib_failure');
        $this->addSql('ALTER TABLE library_scan DROP lyrics_not_found');
        $this->addSql('ALTER TABLE library_scan DROP lyrics_downloaded');
        $this->addSql('ALTER TABLE track DROP lyrics_looked_up_at');
        $this->addSql('ALTER TABLE track DROP instrumental');
        $this->addSql('ALTER TABLE track DROP downloaded_synced_lyrics');
        $this->addSql('ALTER TABLE track DROP downloaded_lyrics');
    }
}
