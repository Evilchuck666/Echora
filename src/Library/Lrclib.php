<?php

namespace App\Library;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Finds the lyrics of a track on LRCLIB (https://lrclib.net, docs/decisions/0025), a free and open database of
 * lyrics, many of them synchronized, for the tracks whose tags have none.
 *
 * A track is asked for by its artist, title, album and duration, which LRCLIB matches within 2 seconds; then without
 * the album, which often differs ("(2014 Deluxe Edition)"). An empty LRCLIB_URL turns the lookups off.
 *
 * As LRCLIB asks (lrclib.net/docs, "Rate Limiting"): one request at a time, named after Echora and its version,
 * spaced out to stay under its limit (about 90 a minute for an identified client, far more with a registered
 * application's key, LRCLIB_API_KEY); and a refusal (429) or an overload (503) is waited out as long as its
 * Retry-After says, with some jitter, then asked again. One that asks for too long a wait, or a third in a row, stops
 * the lookups until the next scan, rather than insisting into a ban.
 */
final class Lrclib
{
    private const string HOMEPAGE = 'https://github.com/Evilchuck666/Echora';

    /** About 85 requests a minute, under the ~90 LRCLIB allows a client that names itself. */
    public const float SECONDS_BETWEEN_REQUESTS = 0.7;

    /** With a registered application's key, the 200-500 ms LRCLIB asks for between requests. */
    public const float SECONDS_BETWEEN_REQUESTS_WITH_KEY = 0.25;

    /** A refusal asking to wait longer than this stops the lookups for the scan. */
    public const int MAX_WAIT_SECONDS = 300;

    /** The third refusal in a row for the same request stops the lookups for the scan. */
    public const int MAX_REFUSALS_IN_A_ROW = 3;

    /** How long to wait when a 429 or a 503 says nothing (LRCLIB's 503 usually asks for 1 second). */
    private const array DEFAULT_WAIT_SECONDS = [429 => 60, 503 => 1];

    private ?float $lastRequestAt = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $clock,
        #[Autowire('%env(LRCLIB_URL)%')]
        private readonly string $url,
        #[Autowire('%env(LRCLIB_API_KEY)%')]
        private readonly string $apiKey = '',
        #[Autowire('%api_platform.version%')]
        private readonly string $version = '',
    ) {
    }

    public function isEnabled(): bool
    {
        return '' !== trim($this->url);
    }

    /**
     * @return FoundLyrics|null The lyrics LRCLIB has for the track, or null when it doesn't know it
     *
     * @throws LrclibUnavailable
     */
    public function find(string $artist, string $title, ?string $album, ?int $durationMs): ?FoundLyrics
    {
        $query = ['artist_name' => $artist, 'track_name' => $title];
        if (null !== $durationMs) {
            $query['duration'] = (int) round($durationMs / 1000);
        }

        if (null !== $album && '' !== $album) {
            $found = $this->get([...$query, 'album_name' => $album]);
            if (null !== $found) {
                return $found;
            }
        }

        return $this->get($query);
    }

    /**
     * @param array<string, string|int> $query
     *
     * @throws LrclibUnavailable
     */
    private function get(array $query): ?FoundLyrics
    {
        $headers = ['User-Agent' => \sprintf('Echora%s (%s)', '' === $this->version ? '' : ' v'.$this->version, self::HOMEPAGE)];
        if ('' !== trim($this->apiKey)) {
            $headers['Lrclib-Api-Key'] = trim($this->apiKey);
        }

        for ($refusals = 1;; ++$refusals) {
            $this->waitForTheRateLimit();
            try {
                $response = $this->httpClient->request('GET', rtrim(trim($this->url), '/').'/api/get', [
                    'query' => $query,
                    'headers' => $headers,
                    'timeout' => 20,
                ]);
                $status = $response->getStatusCode();
                if (429 === $status || 503 === $status) {
                    $wait = $this->retryAfter($response->getHeaders(false)['retry-after'][0] ?? null, self::DEFAULT_WAIT_SECONDS[$status]);
                    if ($refusals >= self::MAX_REFUSALS_IN_A_ROW || $wait > self::MAX_WAIT_SECONDS) {
                        throw new LrclibUnavailable(\sprintf('LRCLIB refused more requests for now (HTTP %d, %s; asked to wait %d s).', $status, 429 === $status ? 'rate limit' : 'overloaded', $wait));
                    }
                    // Some jitter, as LRCLIB asks, so that clients turned away together don't come back together.
                    $this->clock->sleep($wait * (1 + random_int(0, 30) / 100));
                    continue;
                }
                if (401 === $status) {
                    throw new LrclibUnavailable('LRCLIB refused the key of LRCLIB_API_KEY (HTTP 401): check it, or leave it empty.');
                }
                if ($status >= 500) {
                    throw new LrclibUnavailable(\sprintf('LRCLIB answered HTTP %d.', $status));
                }
                // 404: not found; any other refusal (a 400 for a query it can't take) is not found either.
                if (200 !== $status) {
                    return null;
                }
                $data = $response->toArray(false);
                break;
            } catch (ExceptionInterface $e) {
                throw new LrclibUnavailable(\sprintf('LRCLIB could not be reached: %s', $e->getMessage()), previous: $e);
            }
        }

        $text = static fn (mixed $value): ?string => \is_string($value) && '' !== trim($value) ? str_replace(["\r\n", "\r"], "\n", trim($value)) : null;
        $synced = $text($data['syncedLyrics'] ?? null);
        $plain = $text($data['plainLyrics'] ?? null) ?? (null === $synced ? null : SyncedLyrics::plain($synced));
        $instrumental = true === ($data['instrumental'] ?? false);

        return null === $plain && !$instrumental ? null : new FoundLyrics($plain, $synced, $instrumental);
    }

    /**
     * The seconds a Retry-After asks to wait: a number of seconds, or a date. Without one, or unreadable, `$default`.
     */
    private function retryAfter(?string $header, int $default): int
    {
        $header = trim((string) $header);
        if (ctype_digit($header)) {
            return (int) $header;
        }
        $date = '' === $header ? false : strtotime($header);

        return false === $date ? $default : max(0, $date - $this->clock->now()->getTimestamp());
    }

    private function waitForTheRateLimit(): void
    {
        $spacing = '' === trim($this->apiKey) ? self::SECONDS_BETWEEN_REQUESTS : self::SECONDS_BETWEEN_REQUESTS_WITH_KEY;
        $now = (float) $this->clock->now()->format('U.u');
        if (null !== $this->lastRequestAt && $now - $this->lastRequestAt < $spacing) {
            $this->clock->sleep($spacing - ($now - $this->lastRequestAt));
        }
        $this->lastRequestAt = (float) $this->clock->now()->format('U.u');
    }
}
