<?php

declare(strict_types=1);

namespace App\Core\Organization\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\OffsetPagination;
use App\Api\Shared\ResponseFactory;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationAccessPolicy;
use App\Core\Organization\Application\OrganizationPage;
use App\Core\Organization\Application\OrganizationPageQuery;
use App\Core\Organization\Application\OrganizationService;
use App\Workspace\Application\WorkspacePreferencesService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class OrganizationAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        OrganizationService $organizations,
        OrganizationAccessPolicy $access,
        ResponseFactory $responses,
        WorkspacePreferencesService $preferences,
    ): ResponseInterface {
        $identity = AuthenticatedIdentity::fromRequest($request);
        $operation = (string) $route->getArgument('operation');
        if ($operation === 'list' || $operation === 'page') {
            $personId = $identity->hasRole('core.superadmin') ? null : $identity->personId;
            if ($operation === 'page') {
                $params = $request->getQueryParams();
                $saved = null;
                if (($params['restorePreferences'] ?? null) === '1') {
                    $saved = $identity->personId === null || $identity->personId === ''
                        ? ['preferences' => [], 'items' => []]
                        : $preferences->getAll($identity, null);
                }
                $query = OrganizationInput::page($params, $saved['preferences'] ?? []);
                $page = $personId === null && !$identity->hasRole('core.superadmin')
                    ? new OrganizationPage([], $query->limit, $query->offset, 0)
                    : $organizations->pageFor($personId, $query);
                if ($saved === null) {
                    return $responses->success($page->toArray());
                }

                if (!isset($params['offset']) && $page->offset > 0 && $page->offset >= $page->total) {
                    $offset = intdiv(max(0, $page->total - 1), $query->limit) * $query->limit;
                    $page = $page->total === 0
                        ? new OrganizationPage([], $query->limit, $offset, 0)
                        : $organizations->pageFor($personId, new OrganizationPageQuery(
                            $query->limit,
                            $offset,
                            $query->search,
                            $query->sort,
                            $query->descending,
                        ));
                }

                return $responses->success($page->toArray() + ['workspacePreferences' => $saved])
                    ->withHeader('Cache-Control', 'private, no-store');
            }
            if ($personId === null && !$identity->hasRole('core.superadmin')) {
                return $responses->success([]);
            }
            return $responses->success(array_map(
                static fn($organization): array => $organization->toArray(),
                $organizations->listFor($personId),
            ));
        }
        if ($operation === 'create') {
            $input = OrganizationInput::organization($request->getParsedBody());
            $organization = $organizations->create($input['code'], $input['name'], $identity->accountId);
            return $organization === null
                ? $responses->error(ApiMessage::VALIDATION_FAILED, httpCode: Status::CONFLICT)
                : $responses->success($organization->toArray())->withStatus(Status::CREATED);
        }

        $organizationId = (string) $route->getArgument('id');
        if (!Uuid::isValid($organizationId)) {
            return $responses->error(ApiMessage::VALIDATION_FAILED);
        }
        $permission = $operation === 'members' ? 'core.organization_memberships.read' : 'core.organization_memberships.manage';
        if (!$access->canAccess($identity, $organizationId, $permission)) {
            return $responses->error(ApiMessage::AUTH_PERMISSION_DENIED, httpCode: Status::FORBIDDEN);
        }
        if ($operation === 'members') {
            $params = $request->getQueryParams();
            if (isset($params['limit']) || isset($params['offset'])) {
                $query = OffsetPagination::fromQuery($params);
                return $responses->success($organizations->memberPage($organizationId, $query->limit, $query->offset));
            }
            // Keep the documented array shape and maximum for clients without pagination.
            $page = $organizations->memberPage($organizationId, 1000, 0);
            $total = $page['pagination']['total'];
            $response = $responses->success($page['items'])->withHeader('X-Total-Count', (string) $total);
            return $total > count($page['items'])
                ? $response->withHeader('Link', '<?limit=100&offset=1000>; rel="next"')
                : $response;
        }
        if ($operation === 'add') {
            $personId = OrganizationInput::member($request->getParsedBody());
            $membership = $organizations->addMember($organizationId, $personId, $identity->accountId);
            return $membership === null
                ? $responses->error(ApiMessage::VALIDATION_FAILED, httpCode: Status::CONFLICT)
                : $responses->success($membership->toArray())->withStatus(Status::CREATED);
        }
        $personId = (string) $route->getArgument('personId');
        if (!Uuid::isValid($personId)) {
            return $responses->error(ApiMessage::VALIDATION_FAILED);
        }
        if ($operation !== 'leave') {
            return $responses->notFound();
        }
        $membership = $organizations->leave($organizationId, $personId, $identity->accountId);
        return $membership === null
            ? $responses->notFound()
            : $responses->success($membership->toArray());
    }
}
