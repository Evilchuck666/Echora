<?php

namespace App\OpenApi;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Favorites\FavoriteKind;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Documents PUT and DELETE /api/{tracks,albums,artists}/{id}/favorite (App\Controller\FavoriteController, a plain
 * Symfony controller) in the OpenAPI specification, so generated clients know about them.
 */
#[AsDecorator(decorates: 'api_platform.openapi.factory')]
final readonly class FavoritesOpenApiFactory implements OpenApiFactoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private OpenApiFactoryInterface $decorated,
    ) {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);

        foreach (FavoriteKind::cases() as $kind) {
            $name = $kind->value;
            $tag = ucfirst($name);
            $id = new Parameter('id', 'path', ucfirst($name).' identifier', true, schema: ['type' => 'string', 'format' => 'uuid']);
            $responses = static fn (string $done): array => [
                '204' => new Response($done),
                '401' => new Response('No valid JWT'),
                '404' => new Response("The $name does not exist"),
            ];

            $openApi->getPaths()->addPath("/api/{$kind->plural()}/{id}/favorite", new PathItem(
                put: new Operation(
                    operationId: "add_favorite_$name",
                    tags: [$tag],
                    responses: $responses("The $name is one of the user's favorites (now, or already was)"),
                    summary: "Adds the $name to the favorites of the user making the request",
                    description: "Idempotent: adding a favorite twice is not an error. The user's favorite {$kind->plural()} are listed by GET /api/favorites/{$kind->plural()}.",
                    parameters: [$id],
                ),
                delete: new Operation(
                    operationId: "remove_favorite_$name",
                    tags: [$tag],
                    responses: $responses("The $name is not one of the user's favorites (now, or already wasn't)"),
                    summary: "Removes the $name from the favorites of the user making the request",
                    description: 'Idempotent: removing a favorite that is not there is not an error.',
                    parameters: [$id],
                ),
            ));
        }

        return $openApi;
    }
}
