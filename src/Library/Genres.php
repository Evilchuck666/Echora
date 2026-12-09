<?php

namespace App\Library;

use App\ApiResource\Genre;
use App\Doctrine\SqlValue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The genres of the library, read from its tracks' tags (docs/decisions/0024): one query for the counts and one for
 * the covers, however many genres there are. A genre is its name, exactly as the tags write it.
 */
final readonly class Genres
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SignedUrlGenerator $signedUrls,
    ) {
    }

    /**
     * Every genre, by name.
     *
     * @return list<Genre>
     */
    public function all(): array
    {
        return $this->load(null);
    }

    /** One genre, or null when no track has it. */
    public function find(string $name): ?Genre
    {
        return '' === $name ? null : ($this->load($name)[0] ?? null);
    }

    /**
     * @return list<Genre>
     */
    private function load(?string $name): array
    {
        $connection = $this->entityManager->getConnection();
        // An empty genre is none (the scanner keeps tags as they are written).
        $where = null === $name ? "t.genre <> ''" : 't.genre = :name';
        $parameters = null === $name ? [] : ['name' => $name];

        // Artists are album artists, as for the albumArtist filter of tracks: a guest on another's album doesn't count.
        $counts = $connection->fetchAllAssociative(
            "SELECT t.genre, COUNT(DISTINCT a.artist_id) AS artists, COUNT(DISTINCT t.album_id) AS albums, COUNT(*) AS tracks
             FROM track t JOIN album a ON a.id = t.album_id
             WHERE $where GROUP BY t.genre ORDER BY t.genre",
            $parameters,
        );
        if ([] === $counts) {
            return [];
        }

        // Covers from several artists rather than four of the same one: the first album (by year, as the library
        // orders them) of each of the artists with the most albums of the genre, then their second ones, and so on.
        $covers = [];
        foreach ($connection->fetchAllAssociative(
            "SELECT genre, album_id FROM (
                 SELECT genre, album_id, ROW_NUMBER() OVER (PARTITION BY genre ORDER BY album_rank, artist_albums DESC, artist_name, artist_id) AS n
                 FROM (
                     SELECT g.genre, g.album_id, g.artist_id, ar.name AS artist_name,
                            ROW_NUMBER() OVER (PARTITION BY g.genre, g.artist_id ORDER BY g.year, g.title, g.album_id) AS album_rank,
                            COUNT(*) OVER (PARTITION BY g.genre, g.artist_id) AS artist_albums
                     FROM (
                         SELECT DISTINCT t.genre, a.id AS album_id, a.artist_id, a.year, a.title
                         FROM track t JOIN album a ON a.id = t.album_id
                         WHERE $where AND (a.cover_path IS NOT NULL OR a.downloaded_cover IS NOT NULL)
                     ) g JOIN artist ar ON ar.id = g.artist_id
                 ) albums
             ) ranked WHERE n <= :max ORDER BY genre, n",
            [...$parameters, 'max' => Genre::MAX_COVERS],
        ) as $row) {
            $covers[SqlValue::string($row['genre'])][] = $this->signedUrls->albumCover(SqlValue::string($row['album_id']));
        }

        $genres = [];
        foreach ($counts as $row) {
            $genre = SqlValue::string($row['genre']);
            $genres[] = new Genre($genre, SqlValue::int($row['artists']), SqlValue::int($row['albums']), SqlValue::int($row['tracks']), $covers[$genre] ?? []);
        }

        return $genres;
    }
}
