<?php

declare(strict_types=1);

namespace App\Workspace\Api;

use App\Api\Shared\OrganizationInput;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Domain\ClientContext;
use App\Shared\Application\HttpError;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceOperationService;
use App\Workspace\Application\WorkspacePreferencesService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use HttpSoft\Message\Response;
use HttpSoft\Message\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class WorkspaceAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        WorkspaceDashboardService $dashboard,
        WorkspaceSearchService $search,
        WorkspaceOperationService $operations,
        WorkspaceTrashService $trash,
        WorkspacePreferencesService $preferences,
        ResponseFactory $responses,
    ): ResponseInterface {
        try {
            $identity = AuthenticatedIdentity::fromRequest($request);
            $operation = (string) $route->getArgument('operation');
            if ($operation === 'context') {
                return $responses->success($dashboard->getContext($identity));
            }
            $idArg = $route->getArgument('id');
            $id = is_string($idArg) ? $idArg : '';

            $body = $request->getParsedBody();
            /** @var array<string, mixed> $body */
            $body = is_array($body) ? $body : [];
            /** @var array<string, mixed> $query */
            $query = $request->getQueryParams();

            $orgId = OrganizationInput::Request->resolve(
                $request,
                required: !in_array($operation, ['preferences_get', 'preferences_set'], true),
            );

            if ($operation === 'trash_thumbnail') {
                $image = $trash->openThumbnail($identity, $orgId, $id);
                return $responses->withLocaleHeaders((new Response(Status::OK))
                    ->withHeader('Content-Type', $image['mime'])
                    ->withHeader('Content-Length', (string) $image['sizeBytes'])
                    ->withHeader('Cross-Origin-Resource-Policy', 'same-origin')
                    ->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox")
                    ->withBody(new Stream($image['stream'])));
            }

            $studentIdParam = $query['studentId'] ?? null;

            $result = match ($operation) {
                'dashboard' => $dashboard->getDashboard(
                    $identity,
                    $orgId,
                    is_string($studentIdParam) ? $studentIdParam : null,
                    ($query['view'] ?? null) === 'student',
                    ClientContext::fromRequest($request)->locale,
                ),
                'search' => $search->search($identity, $orgId, $query, ClientContext::fromRequest($request)->locale),
                'preferences_get' => $preferences->getAll($identity, $orgId === '' ? null : $orgId),
                'preferences_set' => $preferences->set($identity, $orgId === '' ? null : $orgId, $body),
                'execute_action' => $operations->execute($identity, $orgId, $body),
                'list_operations' => $operations->listOperations($identity, $orgId, $query),
                'track_operation' => $operations->trackOperation($identity, $orgId, $body),
                'undo_operation' => $operations->undo($identity, $orgId, $id),
                'cancel_operation' => $operations->cancel($identity, $orgId, $id),
                'retry_operation' => $operations->retry($identity, $orgId, $id),
                'list_trash' => $trash->listTrash($identity, $orgId, $query, ClientContext::fromRequest($request)->locale),
                'move_to_trash' => $trash->moveToTrash(
                    $identity,
                    $orgId,
                    (string) ($body['entityType'] ?? ''),
                    (string) ($body['entityId'] ?? ''),
                    ClientContext::fromRequest($request)->locale,
                ),
                'restore_trash' => $trash->restore(
                    $identity,
                    $orgId,
                    $id,
                    ($body['renameOnConflict'] ?? false) === true,
                ),
                'delete_trash' => $trash->deletePermanent($identity, $orgId, $id),
                'empty_trash' => $trash->emptyTrash($identity, $orgId),
                'empty_organization_trash' => $trash->emptyOrganizationTrash(
                    $identity,
                    $orgId,
                    ($body['confirmed'] ?? null) === true,
                ),
                default => throw new HttpError(404, 'not_found'),
            };

            $response = $responses->success($result);
            if ($request->getMethod() === 'POST' && in_array($operation, ['move_to_trash', 'track_operation'], true)) {
                return $response->withStatus(Status::CREATED);
            }
            return $response;
        } catch (HttpError $error) {
            return $responses->error($error->reason, $error->status, meta: $error->meta);
        }
    }
}
