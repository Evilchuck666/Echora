<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130110527 extends AbstractMigration
{
    /** Doctrine names a table's indexes and foreign keys from a hash of its name: favourite's, then favorite's. */
    private const array GENERATED_NAMES = [
        '62A2CA19A76ED395' => '68C58ED9A76ED395', // user_id
        '62A2CA195ED23C43' => '68C58ED95ED23C43', // track_id
        '62A2CA191137ABCF' => '68C58ED91137ABCF', // album_id
        '62A2CA19B7970CF8' => '68C58ED9B7970CF8', // artist_id
    ];

    /** The names given in the mapping and in the migration that created the table. */
    private const array NAMED = ['user_created', 'user_track', 'user_album', 'user_artist'];

    public function getDescription(): string
    {
        return 'Favorites in American spelling: rename the favourite table, its indexes and constraints, keeping its rows';
    }

    public function up(Schema $schema): void
    {
        $this->rename('favourite', 'favorite', self::GENERATED_NAMES);
    }

    public function down(Schema $schema): void
    {
        $this->rename('favorite', 'favourite', array_flip(self::GENERATED_NAMES));
    }

    /**
     * Renames rather than recreates, which is what the schema diff proposes: dropping the table would lose every
     * user's favorites.
     *
     * @param array<string, string> $generatedNames
     */
    private function rename(string $from, string $to, array $generatedNames): void
    {
        $this->addSql(\sprintf('ALTER TABLE %s RENAME TO %s', $from, $to));
        // Renaming a table keeps its primary key's name; a new install names it after the new table.
        $this->addSql(\sprintf('ALTER TABLE %s RENAME CONSTRAINT %s_pkey TO %s_pkey', $to, $from, $to));
        foreach (self::NAMED as $suffix) {
            $this->addSql(\sprintf('ALTER INDEX %s_%s RENAME TO %s_%s', $from, $suffix, $to, $suffix));
        }
        foreach ($generatedNames as $old => $new) {
            $this->addSql(\sprintf('ALTER INDEX IDX_%s RENAME TO IDX_%s', $old, $new));
            $this->addSql(\sprintf('ALTER TABLE %s RENAME CONSTRAINT FK_%s TO FK_%s', $to, $old, $new));
        }
        $this->addSql(\sprintf('ALTER TABLE %s RENAME CONSTRAINT %s_one_item TO %s_one_item', $to, $from, $to));
    }
}
