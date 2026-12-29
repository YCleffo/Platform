<?php

declare(strict_types=1);

namespace App\Activity\Api;

use App\Activity\Application\ActivityEngineService;
use App\Api\Shared\OrganizationInput;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Domain\ClientContext;
use App\Shared\Application\HttpError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class ActivityAction
{
    public function __construct(private ActivityFeedback $feedback) {}

    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        ActivityEngineService $engine,
        ResponseFactory $responses,
    ): ResponseInterface {
        try {
            $identity = AuthenticatedIdentity::fromRequest($request);
            $operation = (string) $route->getArgument('operation');
            $idArg = $route->getArgument('id');
            $id = is_string($idArg) ? $idArg : '';

            $body = $request->getParsedBody();
            /** @var array<string, mixed> $body */
            $body = is_array($body) ? $body : [];
            /** @var array<string, mixed> $query */
            $query = $request->getQueryParams();

            $orgId = OrganizationInput::Request->resolve($request);
            $locale = ClientContext::fromRequest($request)->locale;

            $publish = true;
            $revision = null;
            if ($operation === 'publish_attempt_results') {
                $publish = array_key_exists('publish', $body) ? $body['publish'] : true;
                if (!is_bool($publish)) {
                    throw new HttpError(422, 'invalid_publish');
                }
                $revision = $body['revision'] ?? null;
                if ($revision !== null && !is_int($revision)) {
                    throw new HttpError(422, 'invalid_revision');
                }
            }

            $result = match ($operation) {
                'modules' => $engine->listModules($identity, $orgId),
                'set_module' => $engine->setModule($identity, $orgId, $id, $body),
                'plugins' => $engine->listPlugins($identity, $orgId),
                'activities' => $engine->listActivities($identity, $orgId, $query, $locale),
                'activity' => $engine->getActivity($identity, $orgId, $id),
                'create_activity' => $engine->createActivity($identity, $orgId, $body),
                'update_activity' => $engine->updateActivity($identity, $orgId, $id, $body),
                'activity_versions' => $engine->listVersions($identity, $orgId, $id),
                'duplicate_activity' => $engine->duplicateActivity($identity, $orgId, $id, $locale),
                'assign_activity' => $engine->assignActivity($identity, $orgId, $id, $body),
                'list_assignments' => $engine->listAssignments($identity, $orgId, $query),
                'revoke_assignment' => $engine->revokeAssignment($identity, $orgId, $id),
                'start_attempt' => $engine->startAttempt($identity, $orgId, $id, $body),
                'get_attempt' => $engine->getAttempt($identity, $orgId, $id),
                'save_draft' => $engine->saveDraft($identity, $orgId, $id, $body),
                'submit_attempt' => $engine->submitAttempt($identity, $orgId, $id, $body),
                'review_attempt' => $engine->reviewAttempt($identity, $orgId, $id, $body),
                'regrade_attempt' => $engine->regradeAttempt($identity, $orgId, $id, $body),
                'publish_attempt_results' => $engine->publishAttemptResults($identity, $orgId, $id, $publish, $revision),
                'list_activity_attempts' => $engine->listActivityAttempts($identity, $orgId, $id, $query),
                'question_bank_list' => $engine->listQuestionBank($identity, $orgId, $query),
                'question_bank_create' => $engine->createQuestionBankItem($identity, $orgId, $body),
                'question_bank_archive' => $engine->archiveQuestionBankItem($identity, $orgId, $id, (bool) ($body['restore'] ?? false)),
                'question_bank_import' => $engine->importQuestionBank($identity, $orgId, $body),
                'analytics' => $engine->analytics($identity, $orgId, $query),
                'bootstrap_typing' => $engine->bootstrapTypingActivity($identity, $orgId),
                'bootstrap_plugin' => $engine->bootstrapPluginActivity($identity, $orgId, $id),
                default => throw new HttpError(404, 'not_found'),
            };

            $plugin = $result['pluginCode'] ?? null;
            $evaluation = $result['evaluation'] ?? null;
            $notes = $result['reviewNotes'] ?? null;
            if (is_string($plugin) && is_array($evaluation) && is_string($evaluation['feedback'] ?? null)) {
                $evaluation['feedback'] = $this->feedback->message(
                    $plugin,
                    $evaluation,
                    is_string($notes) ? $notes : null,
                    $locale,
                );
                $result['evaluation'] = $evaluation;
            }
            $response = $responses->success($result);
            if ($request->getMethod() === 'POST' && in_array($operation, ['create_activity', 'duplicate_activity', 'assign_activity', 'start_attempt', 'question_bank_create'], true)) {
                return $response->withStatus(Status::CREATED);
            }
            return $response;
        } catch (HttpError $error) {
            return $responses->error($error->reason, $error->status, meta: $error->meta);
        }
    }
}
