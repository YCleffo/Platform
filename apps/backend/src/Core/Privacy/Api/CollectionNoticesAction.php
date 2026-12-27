<?php

declare(strict_types=1);

namespace App\Core\Privacy\Api;

use App\Api\Shared\ResponseFactory;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\PrivacyCollectionNoticeService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

final readonly class CollectionNoticesAction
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
        $personId = $route->getArgument('personId');
        if ($personId !== null && !Uuid::isValid($personId)) {
            return $responses->forStatus(404);
        }
        if ($request->getMethod() === 'GET') {
            $items = $personId === null ? $service->pending($actor->personId) : $service->pendingOffline($personId);
            return $responses->success(['items' => $items])
                ->withHeader('Cache-Control', 'private, no-store');
        }
        $input = $request->getParsedBody();
        $version = is_array($input) ? ($input['version'] ?? null) : null;
        $digest = is_array($input) ? ($input['sha256'] ?? null) : null;
        if (!is_string($version) || !is_string($digest) || !is_array($input) || count($input) !== ($personId === null ? 2 : 3)) {
            return $responses->forStatus(422);
        }
        $id = (string) $route->getArgument('id');
        if ($personId !== null) {
            $reference = $input['evidenceReference'] ?? null;
            if (!is_string($reference) || !PrivacyCollectionNoticeService::validDeliveryReference($reference)) {
                return $responses->forStatus(422);
            }
            return $service->issueOffline($actor, $personId, $id, $version, $digest, $reference)
                ? $responses->success(['issued' => true])
                : $responses->forStatus(404);
        }
        return $service->acknowledge($actor, $id, $version, $digest)
            ? $responses->success(['acknowledged' => true])
            : $responses->forStatus(404);
    }
}
