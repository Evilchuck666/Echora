# 0022. Favorites in American spelling, in the API and the database

- **Date:** 2026-11-30
- **Status:** Accepted

## Context

The owner chose American English for all of their projects: first for the READMEs, websites and technical guides,
then for code and interfaces. Echora spelled favorites the British way everywhere, the API included:
- the endpoints `PUT`/`DELETE /api/{tracks,albums,artists}/{id}/favourite` and `GET /api/favourites/{tracks,albums,artists}`;
- the `favourite` field of tracks, albums and artists;
- the `favourite` table, its indexes and constraints, and the classes (`Favourite`, `FavouriteController`...).

## Decision

- **Favorite everywhere.** The endpoints are `/api/{tracks,albums,artists}/{id}/favorite` and
  `/api/favorites/{tracks,albums,artists}` (operations `favorites_<kind>s`), the field is `favorite`, and the classes,
  tests and Bruno collection follow. The other British spellings in the code and its descriptions (neighbours, centred,
  recognised...) changed too; none was part of the API's shape.
- **The table is renamed, not recreated.** The schema diff proposed dropping `favourite` and creating `favorite`,
  which would lose every user's favorites. `Version20261130110527` renames the table, its primary key, the indexes and
  foreign keys Doctrine names after it, and the `favorite_one_item` CHECK; `FavoriteSpellingMigrationTest` runs it both
  ways and checks that the rows and the names survive.
- **The old paths aren't kept.** Echora Web, the only client so far, changed in the same step, and the production image
  builds both together.
- **History keeps its spelling.** The migration that created the table (`Version20261110165633`) and the commit
  messages quoted in older records stay as they were.

## Consequences

- Clients must call the new paths and read `favorite`: the old paths answer 404.
- Updating a server runs the migration, which renames the table in place.
- Echora Web redirects its own old `/favourites` pages and reads queues saved in browsers before the change.

## Origin

Asked by the owner on 2026-11-30, in a session working on all of their repositories, after the documentation had moved
to American English: change the British English of the code and interfaces to American English.

## Commits

- The commit that adds this record, together with Echora Web's.
