<?php

namespace App\Tests\Library;

use App\Library\FoundLyrics;
use App\Library\Lrclib;
use App\Library\LrclibUnavailable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LrclibTest extends TestCase
{
    private MockClock $clock;

    /** @var list<array<mixed>> The queries of the requests made, in order */
    private array $queries = [];

    /** @var list<float> When each request was made, in seconds on the mock clock */
    private array $times = [];

    /** @var list<array<string, string>> The headers of each request, by lower-case name */
    private array $headers = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-09 12:00:00');
    }

    public function testATrackIsAskedForByArtistTitleAlbumAndDurationInSeconds(): void
    {
        $lrclib = $this->lrclib([new MockResponse((string) json_encode([
            'plainLyrics' => "First line\nSecond line",
            'syncedLyrics' => "[00:01.00] First line\n[00:02.00] Second line",
            'instrumental' => false,
        ]))]);

        $found = $lrclib->find('Iron Maiden', 'The Trooper', 'Piece of Mind', 252_600);

        self::assertEquals(new FoundLyrics("First line\nSecond line", "[00:01.00] First line\n[00:02.00] Second line", false), $found);
        self::assertSame([['artist_name' => 'Iron Maiden', 'track_name' => 'The Trooper', 'duration' => '253', 'album_name' => 'Piece of Mind']], $this->queries);
    }

    public function testItNamesEchoraWithItsVersionAndSendsNoKeyWithoutOne(): void
    {
        $this->lrclib([new MockResponse('{"code":404}', ['http_code' => 404])])->find('A', 'B', null, null);

        self::assertSame('Echora v0.1.0 (https://github.com/Evilchuck666/Echora)', $this->headers[0]['user-agent']);
        self::assertArrayNotHasKey('lrclib-api-key', $this->headers[0]);
    }

    public function testATrackNotFoundWithItsAlbumIsAskedForAgainWithoutIt(): void
    {
        $lrclib = $this->lrclib([
            new MockResponse('{"code":404,"name":"TrackNotFound"}', ['http_code' => 404]),
            new MockResponse('{"plainLyrics":"Words","syncedLyrics":null}'),
        ]);

        $found = $lrclib->find('Accept', 'Breaker', 'Breaker (2011 Remaster)', 200_000);

        self::assertEquals(new FoundLyrics('Words', null, false), $found);
        self::assertCount(2, $this->queries);
        self::assertArrayNotHasKey('album_name', $this->queries[1]);
    }

    public function testATrackItDoesNotKnowIsNotFound(): void
    {
        $lrclib = $this->lrclib([
            new MockResponse('{"code":404}', ['http_code' => 404]),
            new MockResponse('{"code":404}', ['http_code' => 404]),
        ]);

        self::assertNull($lrclib->find('Nobody', 'Nothing', 'Nowhere', 100_000));
    }

    public function testAnInstrumentalHasNoWords(): void
    {
        $lrclib = $this->lrclib([new MockResponse('{"plainLyrics":null,"syncedLyrics":null,"instrumental":true}')]);

        self::assertEquals(new FoundLyrics(null, null, true), $lrclib->find('Metallica', 'Orion', null, 507_000));
    }

    public function testSyncedLyricsAloneGiveTheirWordsToo(): void
    {
        $lrclib = $this->lrclib([new MockResponse('{"plainLyrics":"","syncedLyrics":"[00:01.00] Only timed"}')]);

        self::assertEquals(new FoundLyrics('Only timed', '[00:01.00] Only timed', false), $lrclib->find('A', 'B', null, null));
    }

    public function testRequestsAreSpacedOutToStayUnderTheLimit(): void
    {
        $lrclib = $this->lrclib(array_fill(0, 4, new MockResponse('{"code":404}', ['http_code' => 404])));

        $lrclib->find('A', 'One', 'Album', null);
        $lrclib->find('A', 'Two', 'Album', null);

        self::assertCount(4, $this->times);
        foreach ([1, 2, 3] as $i) {
            self::assertEqualsWithDelta(Lrclib::SECONDS_BETWEEN_REQUESTS, $this->times[$i] - $this->times[$i - 1], 0.001);
        }
    }

    public function testWithAKeyItIsSentAndRequestsComeFaster(): void
    {
        $lrclib = $this->lrclib([new MockResponse('{"code":404}', ['http_code' => 404]), new MockResponse('{"code":404}', ['http_code' => 404])], key: 'secret-key');

        $lrclib->find('A', 'B', 'Album', null);

        self::assertSame('secret-key', $this->headers[0]['lrclib-api-key']);
        self::assertEqualsWithDelta(Lrclib::SECONDS_BETWEEN_REQUESTS_WITH_KEY, $this->times[1] - $this->times[0], 0.001);
    }

    public function testARefusalIsWaitedOutAsLongAsItAsksWithSomeJitterThenAskedAgain(): void
    {
        $lrclib = $this->lrclib([
            new MockResponse('{"name":"RateLimitExceeded"}', ['http_code' => 429, 'response_headers' => ['retry-after' => '30']]),
            new MockResponse('{"plainLyrics":"Words"}'),
        ]);

        self::assertEquals(new FoundLyrics('Words', null, false), $lrclib->find('A', 'B', null, null));
        self::assertSame($this->queries[0], $this->queries[1]);
        $waited = $this->times[1] - $this->times[0];
        self::assertGreaterThanOrEqual(30, $waited);
        self::assertLessThanOrEqual(39, $waited);
    }

    public function testAnOverloadWithoutRetryAfterIsWaitedOutASecond(): void
    {
        $lrclib = $this->lrclib([new MockResponse('', ['http_code' => 503]), new MockResponse('{"plainLyrics":"Words"}')]);

        self::assertNotNull($lrclib->find('A', 'B', null, null));
        $waited = $this->times[1] - $this->times[0];
        self::assertGreaterThanOrEqual(1, $waited);
        self::assertLessThanOrEqual(1.3, $waited);
    }

    public function testTooLongAWaitStopsTheLookups(): void
    {
        $lrclib = $this->lrclib([new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '3600']])]);

        try {
            $lrclib->find('A', 'B', null, null);
            self::fail('A wait of an hour should stop the lookups.');
        } catch (LrclibUnavailable $e) {
            self::assertStringContainsString('3600 s', $e->getMessage());
        }
        self::assertCount(1, $this->times, 'Not asked again.');
    }

    public function testAThirdRefusalInARowStopsTheLookups(): void
    {
        $lrclib = $this->lrclib(array_fill(0, 3, new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '5']])));

        try {
            $lrclib->find('A', 'B', null, null);
            self::fail('A third refusal in a row should stop the lookups.');
        } catch (LrclibUnavailable $e) {
            self::assertStringContainsString('HTTP 429, rate limit', $e->getMessage());
        }
        self::assertCount(3, $this->times);
    }

    public function testAKeyRefusedStopsTheLookups(): void
    {
        $this->expectException(LrclibUnavailable::class);
        $this->expectExceptionMessage('LRCLIB_API_KEY');

        $this->lrclib([new MockResponse('{"name":"InvalidApiKeyError"}', ['http_code' => 401])], key: 'wrong')->find('A', 'B', null, null);
    }

    public function testServerAndNetworkErrorsStopTheLookups(): void
    {
        foreach ([new MockResponse('', ['http_code' => 500]), new MockResponse(new TransportException('Connection refused'))] as $response) {
            try {
                $this->lrclib([$response])->find('A', 'B', null, null);
                self::fail('LRCLIB being unavailable should stop the lookups.');
            } catch (LrclibUnavailable $e) {
                self::assertStringContainsString('LRCLIB', $e->getMessage());
            }
        }
    }

    public function testAnEmptyUrlTurnsTheLookupsOff(): void
    {
        self::assertFalse(new Lrclib(new MockHttpClient(), $this->clock, '')->isEnabled());
        self::assertTrue($this->lrclib([])->isEnabled());
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function lrclib(array $responses, string $key = ''): Lrclib
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $this->queries[] = $query;
            $this->times[] = (float) $this->clock->now()->format('U.u');
            $headers = [];
            foreach (\is_array($options['headers'] ?? null) ? $options['headers'] : [] as $header) {
                if (\is_string($header) && str_contains($header, ': ')) {
                    [$name, $value] = explode(': ', $header, 2);
                    $headers[strtolower($name)] = $value;
                }
            }
            $this->headers[] = $headers;
            self::assertSame('https://lrclib.test/api/get', strtok($url, '?'));

            return array_shift($responses) ?? self::fail('No more answers expected from LRCLIB.');
        });

        return new Lrclib($client, $this->clock, 'https://lrclib.test/', $key, '0.1.0');
    }
}
