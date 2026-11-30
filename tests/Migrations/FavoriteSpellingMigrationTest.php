<?php

namespace App\Tests\Migrations;

use App\Doctrine\SqlValue;
use App\Entity\Artist;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * When favorites moved to American spelling (Version20261130110527), the favourite table was renamed with its
 * indexes and constraints, never recreated: every user's favorites stay.
 */
final class FavoriteSpellingMigrationTest extends KernelTestCase
{
    private const string MIGRATION = 'DoctrineMigrations\Version20261130110527';

    public function testFavoritesSurviveTheRenameBothWays(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User('listener', 'listener@example.com', 'Lisa');
        $artist = new Artist('Accept');
        $entityManager->persist($user);
        $entityManager->persist($artist);
        $entityManager->flush();
        $this->connection()->executeStatement(
            'INSERT INTO favorite (id, created_at, user_id, artist_id) VALUES (?, now(), ?, ?)',
            [Uuid::v7()->toRfc4122(), $user->getId()->toRfc4122(), $artist->getId()->toRfc4122()],
        );

        $this->migrate('--down');
        self::assertSame([$artist->getId()->toRfc4122()], $this->artistsIn('favourite'), 'Before: in favourite.');
        self::assertSame($this->expectedNames('favourite', '62A2CA19'), $this->names('favourite'), 'Before: the old names.');

        // A migration runs once per process: a new kernel loads it again (DAMA keeps the same transaction).
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->migrate('--up');

        self::assertSame([$artist->getId()->toRfc4122()], $this->artistsIn('favorite'), 'After: in favorite.');
        self::assertSame($this->expectedNames('favorite', '68C58ED9'), $this->names('favorite'), 'After: the names the mapping expects.');
    }

    /**
     * The table's index and constraint names, sorted, in lower case (PostgreSQL folds unquoted names).
     *
     * @return list<string>
     */
    private function names(string $table): array
    {
        $names = SqlValue::strings($this->connection()->fetchFirstColumn(
            'SELECT indexname FROM pg_indexes WHERE tablename = :table
             UNION SELECT conname FROM pg_constraint WHERE conrelid = CAST(:table AS regclass)',
            ['table' => $table],
        ));
        sort($names);

        return $names;
    }

    /**
     * Its primary key, the four indexes named in the mapping, the CHECK, and the index and foreign key Doctrine names
     * after a hash of the table's name for each of the four relations.
     *
     * @return list<string>
     */
    private function expectedNames(string $table, string $hash): array
    {
        $names = [$table.'_pkey', $table.'_one_item'];
        foreach (['user_created', 'user_track', 'user_album', 'user_artist'] as $suffix) {
            $names[] = $table.'_'.$suffix;
        }
        foreach (['A76ED395', '5ED23C43', '1137ABCF', 'B7970CF8'] as $column) {
            $names[] = strtolower('IDX_'.$hash.$column);
            $names[] = strtolower('FK_'.$hash.$column);
        }
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function artistsIn(string $table): array
    {
        return SqlValue::strings($this->connection()->fetchFirstColumn(\sprintf('SELECT artist_id FROM %s', $table)));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get('doctrine.dbal.default_connection');
    }

    private function migrate(string $direction): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find('doctrine:migrations:execute'));
        $tester->execute(['versions' => [self::MIGRATION], $direction => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful($tester->getDisplay());
    }
}
