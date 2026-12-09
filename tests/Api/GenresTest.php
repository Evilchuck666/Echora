<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\Artist;
use App\Library\LibraryScanner;
use Doctrine\ORM\EntityManagerInterface;

final class GenresTest extends ApiTestCase
{
    use CreatesUsers;

    protected static ?bool $alwaysBootKernel = true;

    private Client $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setDefaultOptions(['auth_bearer' => self::tokenFor(self::createUser())]);
        // tests/Fixtures/music: Test Artist's First Album is Heavy Metal (2 tracks), its Second Album Hard Rock (1);
        // the compilation and the untagged file have no genre.
        self::getContainer()->get(LibraryScanner::class)->scan();
    }

    public function testTheGenresOfTheLibraryAreListedByNameWithTheirCounts(): void
    {
        $this->client->request('GET', '/api/genres');

        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'totalItems' => 2,
            'member' => [
                ['@id' => '/api/genres/Hard%20Rock', 'name' => 'Hard Rock', 'artistCount' => 1, 'albumCount' => 1, 'trackCount' => 1],
                ['@id' => '/api/genres/Heavy%20Metal', 'name' => 'Heavy Metal', 'artistCount' => 1, 'albumCount' => 1, 'trackCount' => 2],
            ],
        ]);
    }

    public function testAGenreShowsSignedCoversOfItsAlbums(): void
    {
        $genre = $this->client->request('GET', '/api/genres/Heavy%20Metal')->toArray();

        self::assertResponseIsSuccessful();
        self::assertSame('Heavy Metal', $genre['name']);
        self::assertIsArray($genre['covers']);
        self::assertCount(1, $genre['covers']);
        self::assertIsString($genre['covers'][0]);
        self::assertMatchesRegularExpression('#/api/albums/[0-9a-f-]+/cover\?.*_hash=#', $genre['covers'][0]);
    }

    public function testCoversComeFromSeveralArtistsBeforeTheSecondAlbumOfAny(): void
    {
        // Every album of the library Heavy Metal, each with a cover: Test Artist has two albums, Unknown Artist and
        // Various Artists one each.
        $this->setGenre('true', 'Heavy Metal');
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement("UPDATE album SET cover_path = 'cover.jpg' WHERE cover_path IS NULL AND downloaded_cover IS NULL");

        $covers = $this->client->request('GET', '/api/genres/Heavy%20Metal')->toArray()['covers'];

        self::assertIsArray($covers);
        self::assertSame(
            [$this->coverOf('First Album'), $this->coverOf('Unknown Album'), $this->coverOf('Compilation'), $this->coverOf('Second Album')],
            array_map(static fn (mixed $url): string => \is_string($url) ? (string) strtok($url, '?') : '', $covers),
        );
    }

    public function testAGenreNoTrackHasIsNotFound(): void
    {
        $this->client->request('GET', '/api/genres/Polka');
        self::assertResponseStatusCodeSame(404);

        // Exact, as the filter of tracks: no partial nor case-insensitive match.
        $this->client->request('GET', '/api/genres/heavy%20metal');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGenreNameMayHoldASlash(): void
    {
        $this->setGenre("title = 'MP3 Song'", 'Rock/Pop');

        $this->client->request('GET', '/api/genres');
        self::assertJsonContains(['member' => [['@id' => '/api/genres/Heavy%20Metal'], ['@id' => '/api/genres/Rock/Pop', 'name' => 'Rock/Pop']]]);

        $this->client->request('GET', '/api/genres/Rock%2FPop');
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['name' => 'Rock/Pop', 'trackCount' => 1]);
    }

    public function testAlbumsCanBeFilteredByGenre(): void
    {
        $this->client->request('GET', '/api/albums?genre=Heavy%20Metal');
        self::assertJsonContains(['totalItems' => 1, 'member' => [['title' => 'First Album']]]);

        $this->client->request('GET', '/api/albums?genre=Polka');
        self::assertJsonContains(['totalItems' => 0]);
    }

    public function testAnAlbumWithSeveralTracksOfTheGenreComesOnceAndTheLibraryOrderStays(): void
    {
        $this->setGenre("title IN ('Opening', 'Second Song', 'MP3 Song')", 'Heavy Metal');

        $albums = $this->client->request('GET', '/api/albums?genre=Heavy%20Metal')->toArray();

        self::assertSame(2, $albums['totalItems']);
        self::assertIsArray($albums['member']);
        self::assertSame(['First Album', 'Second Album'], array_column($albums['member'], 'title'));
    }

    public function testArtistsAreFilteredByTheGenreOfTheirOwnAlbums(): void
    {
        // Guest Artist sings Guest Track, on Various Artists' compilation.
        $this->setGenre("title = 'Guest Track'", 'Heavy Metal');

        $artists = $this->client->request('GET', '/api/artists?genre=Heavy%20Metal')->toArray();

        self::assertIsArray($artists['member']);
        self::assertSame(['Test Artist', 'Various Artists'], array_column($artists['member'], 'name'));
        $this->client->request('GET', '/api/genres/Heavy%20Metal');
        self::assertJsonContains(['artistCount' => 2, 'albumCount' => 2, 'trackCount' => 3]);
    }

    public function testAnArtistWithAlbumsOfSeveralGenresIsInEach(): void
    {
        $artist = $this->findIriBy(Artist::class, ['name' => 'Test Artist']);

        foreach (['Heavy Metal', 'Hard Rock'] as $genre) {
            $this->client->request('GET', '/api/artists?genre='.rawurlencode($genre));
            self::assertJsonContains(['totalItems' => 1, 'member' => [['@id' => $artist]]]);
        }
    }

    public function testTheGenresAreReadInTheSameNumberOfQueriesHoweverManyThereAre(): void
    {
        // The first request also counts what setUp() ran (the account, the end of the scan).
        $this->countQueries('/api/genres');
        $two = $this->countQueries('/api/genres');
        $this->setGenre("title = 'Guest Track'", 'Thrash Metal');
        $this->setGenre("title = 'untagged'", 'Black Metal');

        self::assertSame($two, $this->countQueries('/api/genres'));
        self::assertJsonContains(['totalItems' => 4]);
    }

    public function testGenresNeedASignedInUser(): void
    {
        $this->client->setDefaultOptions([]);
        $this->client->request('GET', '/api/genres');

        self::assertResponseStatusCodeSame(401);
    }

    private function setGenre(string $where, string $genre): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement("UPDATE track SET genre = :genre WHERE $where", ['genre' => $genre]);
    }

    private function coverOf(string $title): string
    {
        $albums = $this->client->request('GET', '/api/albums?title='.rawurlencode($title))->toArray()['member'];
        self::assertIsArray($albums);
        self::assertIsArray($albums[0]);
        self::assertIsString($albums[0]['coverUrl']);

        return (string) strtok($albums[0]['coverUrl'], '?');
    }

    private function countQueries(string $url): int
    {
        $this->client->request('GET', $url);

        return \count(self::getContainer()->get('doctrine.debug_data_holder')->getData()['default'] ?? []);
    }
}
