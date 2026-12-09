<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\State\GenreProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A genre of the library, as the tags of its tracks name it (docs/decisions/0024), with how many artists, albums and
 * tracks it has and a few covers of its albums.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/genres',
            openapi: new Operation(
                summary: 'The genres of the library, by name',
                description: 'Every genre the tracks of the library are tagged with, at once (not paginated). Tracks without a genre form none. '
                    .'Filter artists, albums and tracks by one with their `genre` parameter.',
            ),
            paginationEnabled: false,
            provider: GenreProvider::class,
        ),
        new Get(
            uriTemplate: '/genres/{name}',
            // Tags like "Rock/Pop" are common: the name may hold slashes.
            requirements: ['name' => '.+'],
            openapi: new Operation(summary: 'One genre of the library', description: '404 when no track has it.'),
            provider: GenreProvider::class,
        ),
    ],
    normalizationContext: ['groups' => ['genre:read']],
)]
final readonly class Genre
{
    /** How many album covers a genre shows at most (a 2×2 mosaic). */
    public const int MAX_COVERS = 4;

    /**
     * @param list<string> $covers
     */
    public function __construct(
        #[ApiProperty(description: 'The genre, exactly as the tags write it', identifier: true)]
        #[Groups(['genre:read'])]
        public string $name,
        #[ApiProperty(description: 'How many artists have albums of the genre (album artists, as the albumArtist filter of tracks)')]
        #[Groups(['genre:read'])]
        public int $artistCount,
        #[ApiProperty(description: 'How many albums have tracks of the genre')]
        #[Groups(['genre:read'])]
        public int $albumCount,
        #[ApiProperty(description: 'How many tracks are of the genre')]
        #[Groups(['genre:read'])]
        public int $trackCount,
        #[ApiProperty(
            description: 'Signed URLs of the covers of up to 4 albums of the genre, for a mosaic: the first album of each of the artists with the most albums of it, then their second ones (albums without a cover are skipped). Valid like the coverUrl of an album',
            schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uri'], 'maxItems' => self::MAX_COVERS],
        )]
        #[Groups(['genre:read'])]
        public array $covers,
    ) {
    }
}
