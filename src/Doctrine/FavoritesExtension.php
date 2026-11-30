<?php

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Favorite;
use App\Entity\User;
use App\Favorites\FavoriteKind;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The /api/favorites/{tracks,albums,artists} collections: only the favorites of the user making the request,
 * newest first. API Platform's default order (and App\Doctrine\TrackOrderExtension) step aside, as an order is set.
 */
final readonly class FavoritesExtension implements QueryCollectionExtensionInterface
{
    /** Prefix of the names of those operations, followed by the plural of the kind ("favorites_tracks"). */
    public const string OPERATION_PREFIX = 'favorites_';

    public function __construct(private Security $security)
    {
    }

    public static function isFavoritesOperation(?Operation $operation): bool
    {
        return str_starts_with($operation?->getName() ?? '', self::OPERATION_PREFIX);
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (!self::isFavoritesOperation($operation)) {
            return;
        }
        $kind = FavoriteKind::fromPlural(substr((string) $operation?->getName(), \strlen(self::OPERATION_PREFIX)));
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $item = $queryBuilder->getRootAliases()[0];
        $favorite = $queryNameGenerator->generateJoinAlias('favorite');
        $parameter = $queryNameGenerator->generateParameterName('favorite_user');
        $queryBuilder
            ->innerJoin(Favorite::class, $favorite, Join::WITH, "$favorite.{$kind->value} = $item AND $favorite.user = :$parameter")
            ->setParameter($parameter, $user->getId(), 'uuid')
            ->addOrderBy("$favorite.createdAt", 'DESC')
            ->addOrderBy("$favorite.id", 'DESC');
    }
}
