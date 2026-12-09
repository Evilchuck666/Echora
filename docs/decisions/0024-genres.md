# 0024. Genres: a list with counts and covers, and a genre filter for albums and artists

- **Date:** 2026-12-09
- **Status:** Accepted

## Context

Tracks have had their `genre` tag since the first scanner, with an exact `genre` filter on `/api/tracks`, but nothing
else used it. The owner's library has a genre on every track (8,394), 17 genres in all, and every album and every
artist has a single one. The web client wanted to browse and play the library by genre: a list of the genres, a page
for each with its artists and albums, and playing all its tracks.

## Decision

- **`GET /api/genres`** lists every genre the tracks are tagged with, by name, at once (not paginated: a library has
  a few dozen at most). **`GET /api/genres/{name}`** is one of them, 404 when no track has it. Each has:
  - `name`, exactly as the tags write it;
  - `artistCount`, `albumCount`, `trackCount`;
  - `covers`: up to 4 signed album covers, for a mosaic like the one of playlists.

  `Genre` is a resource without an entity (`App\ApiResource\Genre`, `GenreProvider`, `App\Library\Genres`), read
  from the tracks in two queries however many genres there are: one `GROUP BY` for the counts, one for the covers.
- **A genre is its name, exact.** The same rule as the filter of tracks: no case-insensitive match and no merging of
  spellings. A tag such as "Rock/Pop" is common, so the name may hold slashes (`requirements: .+`): its IRI is
  `/api/genres/Rock/Pop`, and `Rock%2FPop` works too. Tracks without a genre, or with an empty one, form none.
- **The covers come from several artists.** First the first album, by year, of each of the artists with the most
  albums of the genre, then their second ones. Albums without a cover are skipped. The most recently added albums
  would have been the other choice, but a library scanned in one go adds its albums in the order of its folders:
  the four covers would all have come from the same artist.
- **A `genre` filter on `/api/albums` and `/api/artists`** (`App\Doctrine\GenreFilter`), exact:
  - the albums with a track of the genre;
  - the artists with an album of their own with such a track, as the `albumArtist` filter of tracks: a guest on
    another artist's album doesn't count. `artistCount` counts the same artists.

  Albums and artists have no relation to their tracks, so the filter asks the tracks with `EXISTS`. That also keeps
  each item once and leaves the usual order of the list alone.
- **Playing a genre needs nothing new:** clients page through `/api/tracks?genre=`, in the order of the library.

## Consequences

- An album or an artist with tracks of several genres appears under each of them.
- Genres change with the tags: retagging files and scanning again moves tracks from one genre to another. Nothing is
  stored per genre.
- `track.genre` has no index: grouping 8,394 tracks takes about 10 ms. An index would be worth it only for much larger
  libraries.

## Origin

Asked from the echora-web repository (2026-12-09): the owner asked what to build next, and browsing by genre was
proposed once the library showed every track had one.

## Commits

- `52d09b5` feat(genres): list genres with counts and covers, and filter albums and artists by genre
