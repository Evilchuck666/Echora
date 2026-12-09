<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\Doctrine\GenreFilter;
use App\Repository\AlbumRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;

/**
 * An album, identified by its album artist and title.
 */
#[ORM\Entity(repositoryClass: AlbumRepository::class)]
#[ORM\UniqueConstraint(name: 'album_artist_title', columns: ['artist_id', 'title'])]
#[ORM\Index(name: 'album_added_at', columns: ['added_at'])]
#[ApiResource(
    operations: [
        new GetCollection(parameters: [
            'artist' => new QueryParameter(filter: new IriFilter(), property: 'artist', description: 'IRI of the album artist, e.g. /api/artists/{id}'),
            'title' => new QueryParameter(filter: new PartialSearchFilter(), property: 'title', description: 'Part of the album title, case-insensitive'),
            'year' => new QueryParameter(filter: new ExactFilter(), property: 'year', description: 'Release year'),
            'genre' => new QueryParameter(filter: new GenreFilter('album'), schema: ['type' => 'string'], castToArray: false, description: 'Genre, exact (see GET /api/genres): the albums with tracks of it'),
        ]),
        // Before Get, so /albums/recently-added isn't taken for the album with the id "recently-added".
        new GetCollection(
            uriTemplate: '/albums/recently-added',
            name: 'albums_recently_added',
            description: 'The albums of the library, the most recently added first (when a scan first found them; docs/decisions/0019).',
            order: ['addedAt' => 'DESC', 'id' => 'DESC'],
        ),
        new GetCollection(
            uriTemplate: '/favorites/albums',
            name: 'favorites_albums',
            description: 'The albums the user making the request marked as favorites, newest first.',
        ),
        new Get(),
    ],
    normalizationContext: ['groups' => ['album:read']],
    // The order of the library, as GET /api/tracks (App\Doctrine\TrackOrderExtension): album artists by name, then
    // year (no year last, PostgreSQL's ASC) and title; the id makes ties stable across pages. With ?artist= it comes down
    // to year and title. The favorites set their own order first (App\Doctrine\FavoritesExtension), so this one
    // steps aside for them.
    order: ['artist.name' => 'ASC', 'year' => 'ASC', 'title' => 'ASC', 'id' => 'ASC'],
)]
class Album
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[Groups(['album:read', 'track:read'])]
    private Uuid $id;

    /** Path of the cover image, relative to the music library folder. Never exposed. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $coverPath = null;

    /** File name of the cover downloaded from TheAudioDB, in the media folder; used when the album folder has none. Never exposed. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $downloadedCover = null;

    /** When TheAudioDB was last asked for the cover of this album, found or not. Never exposed. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $coverLookedUpAt = null;

    /**
     * Signed URL of the cover image, usable without an Authorization header
     * (e.g. as the src of an <img>). Not stored: filled when the album is serialized.
     */
    #[ApiProperty(description: 'Signed URL of the cover image (from the album folder, or else TheAudioDB), or null when there is none; works without an Authorization header, e.g. as the src of an <img>')]
    #[Groups(['album:read', 'track:read'])]
    private ?string $coverUrl = null;

    /**
     * Whether the user the request is authenticated as has this album among their favorites. Not stored: filled
     * when the album is serialized (App\Serializer\FavoriteNormalizer).
     */
    #[ApiProperty(description: 'Whether this album is one of the favorites of the user making the request (PUT or DELETE /api/albums/{id}/favorite)')]
    #[Groups(['album:read'])]
    private bool $favorite = false;

    /** When a scan first found the album: what GET /api/albums/recently-added orders by. */
    #[ORM\Column]
    #[ApiProperty(description: 'When a scan first found the album in the library (GET /api/albums/recently-added lists the latest first)')]
    #[Groups(['album:read'])]
    private \DateTimeImmutable $addedAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        #[Groups(['album:read'])]
        private Artist $artist,
        #[ORM\Column(length: 255)]
        #[Groups(['album:read', 'track:read'])]
        private string $title,
        #[ORM\Column(nullable: true)]
        #[Groups(['album:read', 'track:read'])]
        private ?int $year = null,
    ) {
        $this->id = Uuid::v7();
        $this->addedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getArtist(): Artist
    {
        return $this->artist;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getAddedAt(): \DateTimeImmutable
    {
        return $this->addedAt;
    }

    public function getYear(): ?int
    {
        return $this->year;
    }

    public function setYear(?int $year): void
    {
        $this->year = $year;
    }

    public function getCoverPath(): ?string
    {
        return $this->coverPath;
    }

    public function setCoverPath(?string $coverPath): void
    {
        $this->coverPath = $coverPath;
    }

    public function getDownloadedCover(): ?string
    {
        return $this->downloadedCover;
    }

    public function setDownloadedCover(?string $downloadedCover): void
    {
        $this->downloadedCover = $downloadedCover;
    }

    public function getCoverLookedUpAt(): ?\DateTimeImmutable
    {
        return $this->coverLookedUpAt;
    }

    public function setCoverLookedUpAt(?\DateTimeImmutable $coverLookedUpAt): void
    {
        $this->coverLookedUpAt = $coverLookedUpAt;
    }

    /** Whether the album has a cover to serve, local or downloaded. */
    public function hasCover(): bool
    {
        return null !== $this->coverPath || null !== $this->downloadedCover;
    }

    public function getCoverUrl(): ?string
    {
        return $this->coverUrl;
    }

    public function setCoverUrl(?string $coverUrl): void
    {
        $this->coverUrl = $coverUrl;
    }

    public function isFavorite(): bool
    {
        return $this->favorite;
    }

    public function setFavorite(bool $favorite): void
    {
        $this->favorite = $favorite;
    }
}
