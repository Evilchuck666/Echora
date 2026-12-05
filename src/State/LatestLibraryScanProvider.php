<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\LibraryScan;
use App\Library\LibraryScans;
use App\Repository\LibraryScanRepository;

/**
 * GET /api/library/scan: the latest scan (404 when the library was never scanned).
 *
 * Clients ask for it again and again while a scan runs: a scan that nobody runs any more (its process died) is failed
 * first, so that they see it stop instead of following frozen progress forever.
 *
 * @implements ProviderInterface<LibraryScan>
 */
final readonly class LatestLibraryScanProvider implements ProviderInterface
{
    public function __construct(
        private LibraryScanRepository $scans,
        private LibraryScans $libraryScans,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?LibraryScan
    {
        $this->libraryScans->failAbandoned();

        return $this->scans->findLatest();
    }
}
