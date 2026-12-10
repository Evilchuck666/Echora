# 0025. Lyrics looked up on LRCLIB, and given line by line with their timing

- **Date:** 2026-12-09
- **Status:** Accepted

## Context

Lyrics only came from the tags of the files. In the owner's library, 235 of 8,394 tracks had them (3 %), none
synchronized, and the music folder has no `.lrc` files. Everything else was complete: covers, artist images,
ReplayGain, durations.

[LRCLIB](https://lrclib.net) is a free and open database of lyrics, without a key, many of them synchronized line by
line (LRC). `GET /api/get` with a track's artist, title, album and duration answers with `plainLyrics`,
`syncedLyrics` and `instrumental`. It also answers without the album, and matches the duration within 2 seconds.

The web client wanted lyrics for most of the library, and a lyrics panel that follows the music.

## Decision

- **A last scan step looks the lyrics up** (`App\Library\TrackLyrics`, phase `lyrics`), for the tracks without
  lyrics in their tags (`App\Library\Lrclib`):
  - one track at a time, in the order of the library, with the album first, then without it, since editions such as
    "(2014 Deluxe Edition)" often differ;
  - a track LRCLIB doesn't know is asked again a month later, as its database grows; one it knows as instrumental
    never again;
  - within LRCLIB's limits (lrclib.net/docs, "Rate Limiting"). It allows about 90 requests a minute to a client
    that names itself with its version (`User-Agent: Echora v0.1.0 (...)`):
    - requests are spaced 0.7 s apart, about 85 a minute;
    - a refusal (429) or an overload (503) is waited out as long as its `Retry-After` says, plus up to 30 % of
      jitter, as LRCLIB requires, then asked again;
    - a third refusal in a row, a wait of more than 5 minutes, a server error or a network error stops the lookups
      until the next scan rather than insisting into a ban, as with TheAudioDB (`lrclibFailure` in the report);
  - `LRCLIB_API_KEY`, optional: the key of an application registered at lrclib.net/developers, sent as
    `Lrclib-Api-Key`, which LRCLIB allows far more requests (about 6,000 a minute); requests are then spaced
    0.25 s apart;
  - skipped by offline scans, and by any scan when `LRCLIB_URL` is empty.
- **Kept apart from the tags.** Found lyrics live in `downloadedLyrics` and `downloadedSyncedLyrics`, as downloaded
  covers do, so reading the file again doesn't lose them. The tags' lyrics always win. A track retagged as another
  song (a new title or artist) forgets them and is looked up again.
- **The API reads LRC, so clients don't have to.** A single track gives:
  - `lyrics`, the words;
  - `syncedLyrics`, each line with the second it starts at (`[{time, text}]`, in order; an empty text is a pause);
  - `lyricsSource`, `tags` or `lrclib`, so clients can credit LRCLIB.

  Every track says `hasLyrics` and `instrumental`. LRC that a tagger wrote in the tags is read the same way
  (`App\Library\SyncedLyrics`: several timestamps per line, `[offset:]`, other tags left out).

## Consequences

- The artist, title, album and duration of each track without lyrics are sent to lrclib.net, as TheAudioDB already
  receives artist and album names. Set `LRCLIB_URL` empty to never contact it.
- The first scan of a large library asks for nearly every track: about 8,100 for the owner's, a little more than a
  request each (the second try without the album), so about 2 hours without a key. The music the scan found is
  available meanwhile, but another scan can't start until it ends. Later scans only ask for new tracks, and once a
  month for those not found.
- Lyrics found on LRCLIB are written by its community and may be wrong or out of step; the tags of a file always
  replace them.

## Origin

Asked from the echora-web repository (2026-12-09): the owner asked what else to build, and lyrics were proposed once
the library showed almost every track lacked them. The owner accepted sending the tracks' details to LRCLIB, with a
setting to turn it off.

The first real scan asked as fast as it could and was refused (429) after 23 tracks in 2 seconds, all of them found
(11 synchronized). Reading LRCLIB's documentation then gave the pace, `Retry-After` and the optional key above.

## Commits

- The commit that adds this record.
