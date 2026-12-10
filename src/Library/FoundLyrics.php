<?php

namespace App\Library;

/**
 * What LRCLIB knows of a track's lyrics: the words, their timing as LRC, or that the track is instrumental.
 */
final readonly class FoundLyrics
{
    public function __construct(
        public ?string $plain,
        public ?string $synced,
        public bool $instrumental,
    ) {
    }
}
