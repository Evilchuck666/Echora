<?php

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Forgets the queries kept for the profiler whenever the entity manager is cleared.
 *
 * Batch work clears the entity manager to free memory (LibraryScanner and AlbumCovers do it every batch), but in debug
 * mode DoctrineBundle keeps every query, with its backtrace, for the profiler: a library scan makes tens of thousands,
 * and ran out of memory in development (docs/decisions/0023). Requests never clear it, so their profiles stay
 * complete. Nothing to forget without a profiler (production): the holder is then missing or receives nothing.
 */
#[AsDoctrineListener(event: Events::onClear)]
final readonly class ClearProfiledQueriesListener
{
    public function __construct(
        #[Autowire(service: 'doctrine.debug_data_holder')]
        private ?DebugDataHolder $queries = null,
    ) {
    }

    public function onClear(): void
    {
        $this->queries?->reset();
    }
}
