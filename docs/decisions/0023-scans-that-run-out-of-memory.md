# 0023. Library scans that run out of memory, and a memory limit for today's media

- **Date:** 2026-12-05
- **Status:** Accepted

## Context

A full scan of the owner's library (8,394 FLAC files), asked for from Echora Web, stopped at 1,001 files and stayed
`running`, with its progress frozen, until the next scan was asked for. Running it again from the console showed three
causes, all measured:
- **The profiler kept every query.** In debug mode (development), DoctrineBundle keeps each query with its backtrace
  for the profiler. A scan makes tens of thousands of queries: PHP ran out of its 128 MB in
  `BacktraceDebugDataHolder::addQuery()`, after about 2,200 files.
- **Listing the library took 69 MB.** `LibraryScanner` kept the Finder's `SplFileInfo` object of every file, about
  8.6 KB each (PHP gives each one a buffer for the longest possible path), and `sortByName()` holds them all too. The
  paths alone take 1.4 MB. This also applies to production, which has the same 128 MB: a somewhat larger library
  would run out of memory while listing it.
- **A fatal error leaves the scan `running`.** Running out of memory ends PHP without reaching the scan's
  `catch (\Throwable)`, so the scan is only failed when the next one is asked for ([0015](0015-library-scans-through-the-api.md)).

PHP's default `memory_limit` (128 MB in `php.ini-development` and `php.ini-production`) had never been changed.

## Decision

- **The scanner lists paths, sizes and modification times only**, sorted by itself (`ksort`), and makes an
  `SplFileInfo` for one file at a time, when it reads it.
- **The profiler forgets the queries whenever the entity manager is cleared** (`ClearProfiledQueriesListener`, on
  Doctrine's `onClear`). Only batch work clears it (the scanner and its album covers step, every batch), so request
  profiles stay complete. Without a profiler (production) it does nothing.
- **`GET /api/library/scan` fails a scan that nobody runs any more**, as asking for a scan already did: one `running`
  while nobody holds its lock. Clients following a scan see it fail instead of waiting forever. The check now takes the
  lock before reading the scan again, as a scan finishing between the two would otherwise be marked failed; with
  clients asking every second, that would happen.
- **`memory_limit` is 512 MB** (`frankenphp/conf.d/10-app.ini`: development and production, web server, workers and
  console), because the owner asked for a limit that makes sense today. GD decodes an image into about 5 bytes a pixel:
  a 24-megapixel phone photo, which fits the 5 MB limit for profile pictures, already needs some 120 MB.

## Consequences

- A full scan of the library above, in debug mode and with the old limit of 128 MB, finishes; it ran out of memory
  before.
- Each PHP thread may use up to 512 MB: a request or a worker that leaks memory takes longer to be stopped. The Opus
  workers still restart past 256 MB (`--memory-limit`).
- The error of a dead scan says it was interrupted and points to the server's logs, without the cause itself, which
  only the dead process knew.

## Origin

The owner reported the scan stuck at about 1,001 songs (2026-12-05) and asked to stop it and run a full scan from the
console while watching for problems. Once the causes were shown, the owner asked for the fixes and for a memory limit
that makes sense today.

## Commits

- The commit that adds this record.
