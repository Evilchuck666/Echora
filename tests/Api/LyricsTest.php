<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use ApiPlatform\Test\Client;
use App\Entity\Track;
use App\Library\LibraryScanner;
use App\Library\Lrclib;
use App\Library\ScanReport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Lyrics looked up on LRCLIB for the tracks whose tags have none (docs/decisions/0025). The fixtures: Opening and
 * MP3 Song have lyrics in their tags; Second Song, Guest Track and untagged have none.
 */
final class LyricsTest extends ApiTestCase
{
    use CreatesUsers;

    protected static ?bool $alwaysBootKernel = true;

    private Client $client;

    /** @var list<string> Titles asked for, in order */
    private array $asked = [];

    /** @var array<string, array<string, mixed>> What the fake LRCLIB answers for each title it knows */
    private array $known = [];

    /** Status of every answer of the fake LRCLIB: 200, or a refusal such as 429. */
    private int $status = 200;

    /** How many of the next requests the fake LRCLIB refuses (429, "Retry-After: 2") before answering again. */
    private int $refuseNext = 0;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->setDefaultOptions(['auth_bearer' => self::tokenFor(self::createUser())]);
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $title = $query['track_name'] ?? null;
            \assert(\is_string($title));
            // The request without the album, after one with it, isn't counted: a track asked for once.
            if (isset($query['album_name'])) {
                $this->asked[] = $title;
            }
            if (200 !== $this->status) {
                return new MockResponse('', ['http_code' => $this->status, 'response_headers' => ['retry-after' => '2']]);
            }
            if ($this->refuseNext > 0) {
                --$this->refuseNext;

                return new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '2']]);
            }

            return isset($this->known[$title])
                ? new MockResponse((string) json_encode($this->known[$title]))
                : new MockResponse('{"code":404,"name":"TrackNotFound"}', ['http_code' => 404]);
        });
        // A mock clock: the waits between requests and after refusals take no time.
        self::getContainer()->set(Lrclib::class, new Lrclib($client, new MockClock(), 'https://lrclib.test'));
    }

    public function testTheTracksWithoutLyricsAreLookedUpAndGetThemWithTheirTiming(): void
    {
        $report = $this->scan([
            'Second Song' => ['plainLyrics' => "Found line one\nFound line two", 'syncedLyrics' => "[00:00.20] Found line one\n[00:00.70] Found line two"],
        ]);

        // In the order of the library; the tracks with lyrics in their tags aren't asked for.
        self::assertSame(['Second Song', 'untagged', 'Guest Track'], $this->asked);
        self::assertSame(1, $report->lyricsDownloaded);
        self::assertSame(2, $report->lyricsNotFound);
        self::assertNull($report->lrclibFailure);

        $this->showTrack('Second Song');
        self::assertJsonContains([
            'hasLyrics' => true,
            'lyrics' => "Found line one\nFound line two",
            'syncedLyrics' => [['time' => 0.2, 'text' => 'Found line one'], ['time' => 0.7, 'text' => 'Found line two']],
            'lyricsSource' => 'lrclib',
            'instrumental' => false,
        ]);
        $this->client->request('GET', '/api/tracks?title=Second');
        self::assertJsonContains(['member' => [['title' => 'Second Song', 'hasLyrics' => true]]]);
    }

    public function testTheLyricsOfTheTagsComeFirstAndAreCreditedToThem(): void
    {
        $this->scan([]);

        $opening = $this->showTrack('Opening');
        self::assertJsonContains(['lyrics' => "First line of the opening\nSecond line of the opening", 'lyricsSource' => 'tags']);
        // Only their words: unsynchronized lyrics have no timing (fields without a value are left out).
        self::assertArrayNotHasKey('syncedLyrics', $opening);

        $untagged = $this->showTrack('untagged');
        self::assertFalse($untagged['hasLyrics']);
        self::assertArrayNotHasKey('lyrics', $untagged);
        self::assertArrayNotHasKey('lyricsSource', $untagged);
    }

    public function testATrackNotFoundIsAskedForAgainAMonthLaterAndOneFoundNever(): void
    {
        $this->scan(['Second Song' => ['plainLyrics' => 'Words']]);
        $this->asked = [];

        $this->scan([]);
        self::assertSame([], $this->asked);

        $this->entityManager()->getConnection()->executeStatement("UPDATE track SET lyrics_looked_up_at = NOW() - INTERVAL '31 days' WHERE lyrics_looked_up_at IS NOT NULL");
        $this->scan([]);
        self::assertSame(['untagged', 'Guest Track'], $this->asked);
    }

    public function testAnInstrumentalIsSaidSoAndNotAskedForAgain(): void
    {
        $this->scan(['Guest Track' => ['plainLyrics' => null, 'instrumental' => true]]);

        $track = $this->showTrack('Guest Track');
        self::assertJsonContains(['hasLyrics' => false, 'instrumental' => true]);
        self::assertArrayNotHasKey('lyrics', $track);

        $this->entityManager()->getConnection()->executeStatement("UPDATE track SET lyrics_looked_up_at = NOW() - INTERVAL '31 days'");
        $this->asked = [];
        $this->scan([]);
        self::assertSame(['Second Song', 'untagged'], $this->asked);
    }

    public function testARefusalIsWaitedOutAndTheLookupsGoOn(): void
    {
        $this->refuseNext = 1;

        $report = $this->scan(['Second Song' => ['plainLyrics' => 'Words']]);

        // Second Song asked again after the refusal, then the others.
        self::assertSame(['Second Song', 'Second Song', 'untagged', 'Guest Track'], $this->asked);
        self::assertNull($report->lrclibFailure);
        self::assertSame(1, $report->lyricsDownloaded);
    }

    public function testRefusalsInARowStopTheLookupsUntilTheNextScan(): void
    {
        $report = $this->scan([], status: 429);

        // Three times, then it gives up rather than insisting.
        self::assertSame(['Second Song', 'Second Song', 'Second Song'], $this->asked);
        self::assertStringContainsString('429', (string) $report->lrclibFailure);

        $this->asked = [];
        $this->scan([]);
        self::assertSame(['Second Song', 'untagged', 'Guest Track'], $this->asked);
    }

    public function testReadingTheFilesAgainKeepsTheLyricsFound(): void
    {
        $this->scan(['Second Song' => ['plainLyrics' => 'Words']]);

        $this->scan([], full: true);

        $this->showTrack('Second Song');
        self::assertJsonContains(['lyrics' => 'Words', 'lyricsSource' => 'lrclib']);
    }

    public function testAnOfflineScanLooksNothingUp(): void
    {
        $report = $this->scan(['Second Song' => ['plainLyrics' => 'Words']], download: false);

        self::assertSame([], $this->asked);
        self::assertSame(0, $report->lyricsDownloaded);
    }

    /**
     * Scans the fixtures with a fake LRCLIB that knows the given tracks, by title (its answer for them), and nothing
     * else, or answers every request with `$status`.
     *
     * @param array<string, array<string, mixed>> $known
     */
    private function scan(array $known, int $status = 200, bool $full = false, bool $download = true): ScanReport
    {
        $this->known = $known;
        $this->status = $status;

        return self::getContainer()->get(LibraryScanner::class)->scan(full: $full, download: $download);
    }

    /**
     * Asks for a track by its title (then checked with assertJsonContains(), or in what it returns).
     *
     * @return array<mixed>
     */
    private function showTrack(string $title): array
    {
        $track = $this->entityManager()->getRepository(Track::class)->findOneBy(['title' => $title]);
        self::assertInstanceOf(Track::class, $track);
        $body = $this->client->request('GET', '/api/tracks/'.$track->getId()->toRfc4122())->toArray();
        self::assertResponseIsSuccessful();

        return $body;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
