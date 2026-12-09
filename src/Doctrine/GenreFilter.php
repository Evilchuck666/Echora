<?php

namespace App\Doctrine;

use ApiPlatform\Doctrine\Common\Filter\OpenApiFilterTrait;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use App\Entity\Track;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The `genre` filter of albums and artists (docs/decisions/0024): those with a track of that genre, the name exact as
 * for tracks. Albums and artists have no relation to their tracks, so it asks the tracks with EXISTS; that also keeps
 * each album or artist once, in its usual order.
 *
 * `$through` is the path from a track to the filtered item: `album` for albums, `album.artist` for artists (their own
 * albums, as the albumArtist filter of tracks: a guest on another's album doesn't count). Made in the attributes of
 * those resources, as API Platform's own filters are: not a service.
 */
#[Exclude]
final readonly class GenreFilter implements FilterInterface, OpenApiParameterFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;
    use OpenApiFilterTrait;

    public function __construct(private string $through)
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'] ?? null;
        $value = $parameter instanceof Parameter ? $parameter->getValue() : null;
        if (!\is_string($value) || '' === $value) {
            return;
        }

        $item = $queryBuilder->getRootAliases()[0];
        $track = $queryNameGenerator->generateJoinAlias('genre_track');
        $album = $queryNameGenerator->generateJoinAlias('genre_album');
        $name = $queryNameGenerator->generateParameterName('genre');
        [$join, $owner] = match ($this->through) {
            'album' => ['', "$track.album = $item"],
            'album.artist' => [" JOIN $track.album $album", "$album.artist = $item"],
            default => throw new \LogicException(\sprintf('A genre filter goes through "album" or "album.artist", not "%s".', $this->through)),
        };

        $queryBuilder
            ->andWhere(\sprintf('EXISTS (SELECT %s.id FROM %s %s%s WHERE %s AND %s.genre = :%s)', $track, Track::class, $track, $join, $owner, $track, $name))
            ->setParameter($name, $value);
    }
}
