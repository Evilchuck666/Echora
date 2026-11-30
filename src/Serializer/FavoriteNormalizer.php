<?php

namespace App\Serializer;

use App\Entity\Album;
use App\Entity\Artist;
use App\Entity\Track;
use App\Favorites\CurrentFavorites;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Fills Track::$favorite, Album::$favorite and Artist::$favorite for the user making the request, right before
 * they are serialized, in lists, single items and search results alike.
 */
final class FavoriteNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const string ALREADY_CALLED = 'favorite_normalizer_already_called_for_';

    public function __construct(private readonly CurrentFavorites $favorites)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): \ArrayObject|array|string|int|float|bool|null
    {
        \assert($data instanceof Track || $data instanceof Album || $data instanceof Artist);
        $data->setFavorite($this->favorites->contains($data));
        $context[self::ALREADY_CALLED.$data::class] = true;

        return $this->normalizer->normalize($data, $format, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return ($data instanceof Track || $data instanceof Album || $data instanceof Artist) && !isset($context[self::ALREADY_CALLED.$data::class]);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Track::class => false, Album::class => false, Artist::class => false];
    }
}
