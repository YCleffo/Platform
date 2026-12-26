<?php

declare(strict_types=1);

namespace App\Activity\Api;

use App\Activity\Application\Mafia\MafiaService;
use App\Api\Shared\OrganizationInput;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Shared\Application\HttpError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class MafiaAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        MafiaService $service,
        ResponseFactory $responses,
    ): ResponseInterface {
        try {
            $identity = AuthenticatedIdentity::fromRequest($request);
            $org = OrganizationInput::PlatformHeader->resolve($request);
            $operation = $route->getArgument('operation');
            $rawId = $route->getArgument('id');
            $id = is_string($rawId) ? $rawId : '';
            $body = $request->getParsedBody() ?? [];
            if (!is_array($body) || ($body !== [] && array_is_list($body))) {
                throw new HttpError(422, 'invalid_input');
            }
            /** @var array<string,mixed> $body */
            $result = match ($operation) {
                'mafia_games' => $service->games($identity, $org, $this->offset($request)),
                'mafia_create' => $service->create($identity, $org, $body),
                'mafia_game' => $service->get($identity, $org, $id),
                'mafia_command' => $service->command($identity, $org, $id, $body),
                default => throw new HttpError(404, 'not_found'),
            };
            $response = $responses->success($result);
            return $operation === 'mafia_create' ? $response->withStatus(Status::CREATED) : $response;
        } catch (HttpError $e) {
            return $responses->error($e->reason, $e->status, meta: $e->meta);
        }
    }

    private function offset(ServerRequestInterface $request): int
    {
        $offset = $request->getQueryParams()['offset'] ?? '0';
        if (!is_string($offset) || preg_match('/\A[0-9]{1,7}\z/', $offset) !== 1) {
            throw new HttpError(422, 'invalid_input');
        }
        return (int) $offset;
    }
}
