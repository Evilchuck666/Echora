<?php

namespace App\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Genre;
use App\Library\Genres;

/**
 * GET /api/genres and /api/genres/{name}: the genres of the library, in two queries however many there are.
 *
 * @implements ProviderInterface<Genre>
 */
final readonly class GenreProvider implements ProviderInterface
{
    public function __construct(private Genres $genres)
    {
    }

    /**
     * @return list<Genre>|Genre|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|Genre|null
    {
        if ($operation instanceof CollectionOperationInterface) {
            return $this->genres->all();
        }
        $name = $uriVariables['name'] ?? null;

        // Null: API Platform answers 404.
        return \is_string($name) ? $this->genres->find($name) : null;
    }
}
