<?php

declare(strict_types=1);

namespace App\Core\Privacy\Api;

use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\PrivacyCollectionNoticeService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

final readonly class OwnCollectionNoticesAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        PrivacyCollectionNoticeService $service,
        ResponseFactory $responses,
    ): ResponseInterface {
        $actor = AuthenticatedIdentity::fromRequest($request);
        if ($actor->personId === null) {
            return $responses->forStatus(403);
        }
        if ($request->getMethod() === 'GET') {
            return $responses->success(['items' => $service->pending($actor->personId)])
                ->withHeader('Cache-Control', 'private, no-store');
        }
        $input = $request->getParsedBody();
        $version = is_array($input) ? ($input['version'] ?? null) : null;
        $digest = is_array($input) ? ($input['sha256'] ?? null) : null;
        if (!is_string($version) || !is_string($digest) || !is_array($input) || count($input) !== 2) {
            return $responses->forStatus(422);
        }
        return $service->acknowledge($actor, (string) $route->getArgument('id'), $version, $digest)
            ? $responses->success(['acknowledged' => true])
            : $responses->forStatus(404);
    }
}
