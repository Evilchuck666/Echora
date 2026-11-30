<?php

namespace App\Controller;

use App\Entity\User;
use App\Favorites\CurrentFavorites;
use App\Favorites\FavoriteKind;
use App\Repository\FavoriteRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * PUT adds a track, album or artist to the favorites of the user making the request, DELETE removes it. Both are
 * idempotent and answer 204 whether or not it was a favorite before; 404 if the item doesn't exist.
 * Documented by App\OpenApi\FavoritesOpenApiFactory.
 */
final class FavoriteController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FavoriteRepository $favorites,
        private readonly CurrentFavorites $currentFavorites,
    ) {
    }

    #[Route('/api/{kind}/{id}/favorite', name: 'favorite', requirements: ['kind' => 'tracks|albums|artists', 'id' => Requirement::UUID], methods: ['PUT', 'DELETE'])]
    public function __invoke(Request $request, string $kind, string $id): Response
    {
        $user = $this->getUser();
        \assert($user instanceof User);
        $class = FavoriteKind::fromPlural($kind)->entityClass();
        $item = $this->entityManager->find($class, Uuid::fromString($id))
            ?? throw $this->createNotFoundException(\sprintf('No %s with this id.', FavoriteKind::fromPlural($kind)->value));

        if ($request->isMethod('PUT')) {
            $this->favorites->add($user, $item);
        } else {
            $this->favorites->remove($user, $item);
        }
        $this->currentFavorites->forget();

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
