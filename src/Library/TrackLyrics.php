<?php

namespace App\Library;

use App\Repository\TrackRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Looks up on LRCLIB the lyrics of the tracks whose tags have none, as the last step of a library scan
 * (docs/decisions/0025).
 *
 * One track at a time, in the order of the library. A track LRCLIB doesn't know is asked again a month later (its
 * database grows); one it knows as instrumental never again. The first scan of a large library asks for every
 * track, which takes a while; later ones only for new tracks. A refusal or an error of LRCLIB stops the lookups
 * until the next scan.
 */
final readonly class TrackLyrics
{
    private const string LOOK_UP_AGAIN_AFTER = '30 days';

    /** Tracks loaded, saved and let go together: the entity manager is cleared after each batch (memory, 0023). */
    private const int BATCH_SIZE = 50;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TrackRepository $tracks,
        private Lrclib $lrclib,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool                                       $download Whether to look lyrics up (not for an offline scan)
     * @param (callable(ScanPhase, int, int): void)|null $progress Told how many tracks are done, out of how many
     */
    public function update(bool $download, ScanReport $report, ?callable $progress = null): void
    {
        $progress ??= static function (ScanPhase $phase, int $done, int $total): void {};
        $ids = $download && $this->lrclib->isEnabled()
            ? $this->tracks->findIdsNeedingLyrics($this->clock->now()->modify('-'.self::LOOK_UP_AGAIN_AFTER))
            : [];
        $total = \count($ids);
        $done = 0;
        $progress(ScanPhase::Lyrics, 0, $total);

        foreach (array_chunk($ids, self::BATCH_SIZE) as $batch) {
            $tracks = $this->tracks->findWithAlbumAndArtist($batch);
            foreach ($batch as $id) {
                $progress(ScanPhase::Lyrics, $done++, $total);
                $track = $tracks[$id] ?? null;
                if (null === $track) {
                    continue;
                }
                try {
                    $found = $this->lrclib->find($track->getArtist()->getName(), $track->getTitle(), $track->getAlbum()->getTitle(), $track->getDurationMs());
                } catch (LrclibUnavailable $e) {
                    // Stop asking for this scan; the tracks left are looked up next time.
                    $report->lrclibFailure = $e->getMessage();
                    $this->entityManager->flush();
                    $this->entityManager->clear();

                    return;
                }
                $track->setDownloadedLyrics($found, $this->clock->now());
                if (null !== $found?->plain) {
                    ++$report->lyricsDownloaded;
                } elseif (null === $found) {
                    ++$report->lyricsNotFound;
                }
            }
            $this->entityManager->flush();
            $this->entityManager->clear();
        }

        $progress(ScanPhase::Lyrics, $total, $total);
    }
}
