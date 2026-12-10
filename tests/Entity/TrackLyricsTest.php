<?php

namespace App\Tests\Entity;

use App\Entity\Album;
use App\Entity\Artist;
use App\Entity\Track;
use App\Library\AudioMetadata;
use App\Library\FoundLyrics;
use PHPUnit\Framework\TestCase;

/**
 * The lyrics of a track: from its tags, or found on LRCLIB (docs/decisions/0025).
 */
final class TrackLyricsTest extends TestCase
{
    private Artist $artist;
    private Album $album;

    protected function setUp(): void
    {
        $this->artist = new Artist('Accept');
        $this->album = new Album($this->artist, 'Breaker');
    }

    public function testLyricsFoundStayWhenTheFileIsReadAgainAndGoWhenItBecomesAnotherSong(): void
    {
        $track = new Track('Accept/Breaker/02.flac', $this->album, $this->artist, $this->metadata('Breaker'));
        $track->setDownloadedLyrics(new FoundLyrics('Words', '[00:01.00] Words', false), new \DateTimeImmutable());

        // The same song, read again (new ReplayGain tags, a fixed track number...).
        $track->update($this->album, $this->artist, $this->metadata('Breaker'));
        self::assertSame('Words', $track->getLyrics());
        self::assertSame([['time' => 1.0, 'text' => 'Words']], $track->getSyncedLyrics());

        // Retagged as another song: the lyrics found for the old one go, and it is looked up again.
        $track->update($this->album, $this->artist, $this->metadata('Starlight'));
        self::assertNull($track->getLyrics());
        self::assertFalse($track->getHasLyrics());
        self::assertTrue($track->needsLyricsLookup(new \DateTimeImmutable('-30 days')));
    }

    public function testLrcInTheTagsGivesItsWordsAndItsTiming(): void
    {
        $track = new Track('Accept/Breaker/01.flac', $this->album, $this->artist, $this->metadata('Starlight', "[00:01.50] Starlight\n[00:03.00] Shine on"));

        self::assertSame("Starlight\nShine on", $track->getLyrics());
        self::assertSame([['time' => 1.5, 'text' => 'Starlight'], ['time' => 3.0, 'text' => 'Shine on']], $track->getSyncedLyrics());
        self::assertSame('tags', $track->getLyricsSource());
        self::assertFalse($track->needsLyricsLookup(new \DateTimeImmutable()));
    }

    public function testAnInstrumentalHasNoLyricsAndIsNotLookedUpAgain(): void
    {
        $track = new Track('Accept/Breaker/09.flac', $this->album, $this->artist, $this->metadata('Instrumental'));
        $track->setDownloadedLyrics(new FoundLyrics(null, null, true), new \DateTimeImmutable('-1 year'));

        self::assertTrue($track->isInstrumental());
        self::assertFalse($track->getHasLyrics());
        self::assertFalse($track->needsLyricsLookup(new \DateTimeImmutable()));
    }

    private function metadata(string $title, ?string $lyrics = null): AudioMetadata
    {
        return new AudioMetadata(
            title: $title, artist: 'Accept', albumArtist: 'Accept', album: 'Breaker', year: 1981,
            trackNumber: 1, discNumber: null, genre: 'Heavy Metal', lyrics: $lyrics, durationMs: 200_000,
            format: 'flac', mimeType: 'audio/flac', fileSize: 1, fileModifiedAt: 0,
        );
    }
}
