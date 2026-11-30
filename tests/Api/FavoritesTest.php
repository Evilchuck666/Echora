<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\Album;
use App\Entity\Artist;
use App\Entity\Track;
use App\Entity\User;
use App\Library\LibraryScanner;
use App\Repository\TrackRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Favorite tracks, albums and artists of each user (docs/decisions/0009).
 */
final class FavoritesTest extends ApiTestCase
{
    use CreatesUsers;

    protected static ?bool $alwaysBootKernel = true;

    private Client $client;
    private User $listener;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->listener = self::createUser();
        $this->client->setDefaultOptions(['auth_bearer' => self::tokenFor($this->listener)]);
        // Scans tests/Fixtures/music (MUSIC_LIBRARY_PATH in .env.test).
        self::getContainer()->get(LibraryScanner::class)->scan(download: false);
    }

    /**
     * @return iterable<string, array{class-string, array<string, string>, string}>
     */
    public static function kinds(): iterable
    {
        yield 'a track' => [Track::class, ['title' => 'Opening'], 'tracks'];
        yield 'an album' => [Album::class, ['title' => 'First Album'], 'albums'];
        yield 'an artist' => [Artist::class, ['name' => 'Test Artist'], 'artists'];
    }

    /**
     * @param class-string          $class
     * @param array<string, string> $criteria
     */
    #[DataProvider('kinds')]
    public function testAFavoriteIsAddedListedAndRemoved(string $class, array $criteria, string $plural): void
    {
        $iri = (string) $this->findIriBy($class, $criteria);

        $this->client->request('PUT', $iri.'/favorite');
        self::assertResponseStatusCodeSame(204);

        $favorites = $this->client->request('GET', '/api/favorites/'.$plural)->toArray();
        self::assertSame(1, $favorites['totalItems']);
        self::assertIsArray($favorites['member']);
        self::assertIsArray($favorites['member'][0]);
        self::assertSame($iri, $favorites['member'][0]['@id']);
        self::assertTrue($favorites['member'][0]['favorite']);
        $this->client->request('GET', $iri);
        self::assertJsonContains(['favorite' => true]);

        $this->client->request('DELETE', $iri.'/favorite');
        self::assertResponseStatusCodeSame(204);

        $this->client->request('GET', '/api/favorites/'.$plural);
        self::assertJsonContains(['totalItems' => 0]);
        $this->client->request('GET', $iri);
        self::assertJsonContains(['favorite' => false]);
    }

    public function testFavoriteAlbumsStayInTheOrderTheyWereMarkedNotInTheOrderOfTheLibrary(): void
    {
        foreach (['First Album', 'Second Album', 'Compilation'] as $title) {
            $this->client->request('PUT', $this->findIriBy(Album::class, ['title' => $title]).'/favorite');
        }

        $albums = $this->client->request('GET', '/api/favorites/albums')->toArray()['member'];
        self::assertIsArray($albums);

        // Newest first: neither the library's order (First, Second, Compilation) nor by year (First, Compilation, Second).
        self::assertSame(
            ['Compilation', 'Second Album', 'First Album'],
            array_map(static fn (mixed $album): mixed => \is_array($album) ? $album['title'] : null, $albums),
        );
    }

    public function testAddingAndRemovingTwiceIsNotAnError(): void
    {
        $iri = (string) $this->findIriBy(Track::class, ['title' => 'Opening']);

        $this->client->request('PUT', $iri.'/favorite');
        $this->client->request('PUT', $iri.'/favorite');
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', '/api/favorites/tracks');
        self::assertJsonContains(['totalItems' => 1]);

        $this->client->request('DELETE', $iri.'/favorite');
        $this->client->request('DELETE', $iri.'/favorite');
        self::assertResponseStatusCodeSame(204);
    }

    public function testListsSayWhichItemsAreFavorites(): void
    {
        $this->client->request('PUT', $this->findIriBy(Track::class, ['title' => 'Second Song']).'/favorite');

        $tracks = $this->client->request('GET', '/api/tracks')->toArray()['member'];
        self::assertIsArray($tracks);
        $favorites = array_column($tracks, 'favorite', 'title');

        self::assertTrue($favorites['Second Song']);
        self::assertFalse($favorites['Opening']);
    }

    public function testSearchResultsSayWhichItemsAreFavorites(): void
    {
        $this->client->request('PUT', $this->findIriBy(Album::class, ['title' => 'First Album']).'/favorite');

        $this->client->request('GET', '/api/search?q=album');

        self::assertJsonContains(['albums' => [['title' => 'First Album', 'favorite' => true]]]);
    }

    public function testTheNewestFavoritesComeFirst(): void
    {
        foreach (['Opening', 'MP3 Song', 'Second Song'] as $title) {
            $this->client->request('PUT', $this->findIriBy(Track::class, ['title' => $title]).'/favorite');
        }

        $tracks = $this->client->request('GET', '/api/favorites/tracks')->toArray()['member'];
        self::assertIsArray($tracks);

        self::assertSame(['Second Song', 'MP3 Song', 'Opening'], array_column($tracks, 'title'));
    }

    public function testEachUserHasTheirOwnFavorites(): void
    {
        $iri = (string) $this->findIriBy(Track::class, ['title' => 'Opening']);
        $this->client->request('PUT', $iri.'/favorite');
        $other = ['auth_bearer' => self::tokenFor(self::createUser('someone-else'))];

        $this->client->request('GET', '/api/favorites/tracks', $other);
        self::assertJsonContains(['totalItems' => 0]);
        $this->client->request('GET', $iri, $other);
        self::assertJsonContains(['favorite' => false]);

        // Removing it for the other user leaves it for the first one.
        $this->client->request('DELETE', $iri.'/favorite', $other);
        $this->client->request('GET', '/api/favorites/tracks');
        self::assertJsonContains(['totalItems' => 1]);
    }

    public function testAnUnknownItemIsNotFound(): void
    {
        $this->client->request('PUT', '/api/tracks/'.Uuid::v7()->toRfc4122().'/favorite');

        self::assertResponseStatusCodeSame(404);
    }

    public function testFavoritesNeedAJwt(): void
    {
        $iri = (string) $this->findIriBy(Track::class, ['title' => 'Opening']);

        $this->client->request('PUT', $iri.'/favorite', ['auth_bearer' => '']);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/api/favorites/tracks', ['auth_bearer' => '']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testAFavoriteGoesWithItsTrackWhenAScanRemovesIt(): void
    {
        $iri = (string) $this->findIriBy(Track::class, ['title' => 'Opening']);
        $this->client->request('PUT', $iri.'/favorite');

        // As the scanner does when the file is gone.
        self::getContainer()->get(TrackRepository::class)->deleteByPaths(['Test Artist/2020 - First Album/01 - Opening.flac']);

        $this->client->request('GET', '/api/favorites/tracks');
        self::assertJsonContains(['totalItems' => 0]);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function invalidFavorites(): iterable
    {
        yield 'of nothing' => [false, false];
        yield 'of two things' => [true, true];
    }

    #[DataProvider('invalidFavorites')]
    public function testTheDatabaseRefusesAFavoriteOfNothingOrOfTwoThings(bool $withTrack, bool $withAlbum): void
    {
        $connection = self::getContainer()->get(Connection::class);

        try {
            $connection->insert('favorite', [
                'id' => Uuid::v7()->toRfc4122(),
                'user_id' => $this->listener->getId()->toRfc4122(),
                'track_id' => $withTrack ? $connection->fetchOne('SELECT id FROM track LIMIT 1') : null,
                'album_id' => $withAlbum ? $connection->fetchOne('SELECT id FROM album LIMIT 1') : null,
                'created_at' => '2026-11-10 12:00:00',
            ]);
            self::fail('The CHECK constraint should refuse it.');
        } catch (DriverException $e) {
            self::assertSame('23514', $e->getSQLState(), 'A check violation');
        }
    }
}
