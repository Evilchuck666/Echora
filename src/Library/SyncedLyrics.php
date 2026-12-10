<?php

namespace App\Library;

/**
 * Lyrics with their timing, as LRC: "[mm:ss.xx] line" (docs/decisions/0025). Clients get the lines already read
 * (`syncedLyrics` of a track), so none of them has to read LRC.
 *
 * Read as players do: a line may carry several timestamps (a chorus sung again), `[offset:±ms]` moves every line
 * (a positive offset shows them sooner), other tags (`[ar:...]`) and lines without a timestamp are left out, and an
 * empty line keeps its time (a pause in the singing).
 */
final class SyncedLyrics
{
    private const string TIMESTAMP = '/^\[(\d{1,3}):(\d{1,2}(?:[.:]\d{1,3})?)\]/';

    /**
     * Whether a text is LRC: at least half of its lines that aren't empty start with a timestamp.
     */
    public static function isSynced(string $text): bool
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $text)), static fn (string $line): bool => '' !== $line));
        $timed = \count(array_filter($lines, static fn (string $line): bool => 1 === preg_match(self::TIMESTAMP, $line)));

        return $timed > 0 && $timed * 2 >= \count($lines);
    }

    /**
     * The lines of LRC lyrics in the order they are sung, each with when it starts, in seconds.
     *
     * @return list<array{time: float, text: string}>
     */
    public static function lines(string $lrc): array
    {
        $offset = preg_match('/^\[offset:\s*([+-]?\d+)\s*\]/mi', $lrc, $match) ? (int) $match[1] / 1000 : 0.0;
        $lines = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $lrc)) as $line) {
            $line = trim($line);
            $times = [];
            while (preg_match(self::TIMESTAMP, $line, $match)) {
                $times[] = (int) $match[1] * 60 + (float) str_replace(':', '.', $match[2]);
                $line = ltrim(substr($line, \strlen($match[0])));
            }
            foreach ($times as $time) {
                $lines[] = ['time' => round(max(0.0, $time - $offset), 3), 'text' => $line];
            }
        }
        usort($lines, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);

        return $lines;
    }

    /**
     * The words of LRC lyrics without their timing, a line each, as unsynchronized lyrics are kept.
     */
    public static function plain(string $lrc): string
    {
        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", array_column(self::lines($lrc), 'text'))));
    }
}
