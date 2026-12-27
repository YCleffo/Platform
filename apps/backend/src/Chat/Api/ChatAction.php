<?php

declare(strict_types=1);

namespace App\Chat\Api;

use App\Api\Shared\OrganizationInput;
use App\Api\Shared\ResponseFactory;
use App\Chat\Application\ChatService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\RateLimiterUnavailableException;
use App\Shared\Application\HttpError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class ChatAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        ChatService $chat,
        ResponseFactory $responses,
        RateLimiterInterface $rateLimiter,
    ): ResponseInterface {
        try {
            $identity = AuthenticatedIdentity::fromRequest($request);
            $operation = (string) $route->getArgument('operation');
            $write = $request->getMethod() !== 'GET';
            if (!$rateLimiter->consume(
                $write ? 'chat-write' : 'chat-read',
                hash('sha256', $identity->accountId),
                $write ? 180 : 360,
                60,
            )) {
                return $responses->forStatus(Status::TOO_MANY_REQUESTS)->withHeader('Retry-After', '60');
            }
            if ($operation === 'my_organizations') {
                $room = $request->getQueryParams()['roomId'] ?? null;
                return $responses->success($chat->myOrganizations($identity, is_string($room) && $room !== '' ? $room : null));
            }
            $id = $route->getArgument('id');
            $roomId = is_string($id) ? $id : '';
            $messageIdArg = $route->getArgument('messageId');
            $messageId = is_string($messageIdArg) ? $messageIdArg : '';

            $body = $request->getParsedBody();
            /** @var array<string, mixed> $body */
            $body = is_array($body) ? $body : [];
            $targetPersonId = $body['personId'] ?? null;
            $recovery = $body['ownershipRecoveryVersion'] ?? null;
            $organizationRecovery = $operation === 'recover_ownership';
            /** @var array<string, mixed> $query */
            $query = $request->getQueryParams();

            $orgId = OrganizationInput::PlatformHeader->resolve($request);

            $result = match ($operation) {
                'calls' => $chat->calls->list($identity, $orgId, $query),
                'call' => $chat->calls->get($identity, $orgId, $roomId, $query),
                'start_call' => $chat->calls->start($identity, $orgId, $roomId, $body),
                'join_call' => $chat->calls->join($identity, $orgId, $roomId, $body),
                'decline_call' => $chat->calls->respond($identity, $orgId, $roomId, 'decline', $body),
                'leave_call' => $chat->calls->respond($identity, $orgId, $roomId, 'leave', $body),
                'end_call' => $chat->calls->respond($identity, $orgId, $roomId, 'end', $body),
                'rooms' => $chat->listRooms($identity, $orgId, $query),
                'room' => $chat->getRoom($identity, $orgId, $roomId, $query),
                'create_room' => $chat->createRoom($identity, $orgId, $body),
                'messages' => $chat->listMessages($identity, $orgId, $roomId, $query),
                'send_message' => $chat->sendMessage($identity, $orgId, $roomId, $body),
                'edit_message' => $chat->editMessage($identity, $orgId, $roomId, $messageId, (string) ($body['body'] ?? '')),
                'delete_message' => $chat->deleteMessage(
                    $identity,
                    $orgId,
                    $roomId,
                    $messageId,
                    (string) ($body['mode'] ?? $query['mode'] ?? 'for_me'),
                ),
                'react_message' => $chat->toggleReaction(
                    $identity,
                    $orgId,
                    $roomId,
                    (string) ($body['messageId'] ?? $messageId),
                    (string) ($body['emoji'] ?? ''),
                ),
                'read_room' => $chat->markRead(
                    $identity,
                    $orgId,
                    $roomId,
                    isset($body['lastSeenMessageId']) && is_string($body['lastSeenMessageId']) ? $body['lastSeenMessageId'] : null,
                ),
                'ack_delivery' => $chat->acknowledgeDelivery($identity, $orgId, $roomId, (string) ($body['messageId'] ?? '')),
                'pin_message' => $chat->pinMessage(
                    $identity,
                    $orgId,
                    $roomId,
                    isset($body['messageId']) && is_string($body['messageId']) ? $body['messageId'] : ($messageId !== '' ? $messageId : null),
                ),
                'save_draft' => $chat->saveDraft($identity, $orgId, $roomId, $body),
                'room_preferences' => $chat->updateRoomPreferences($identity, $orgId, $roomId, $body),
                'search_messages' => $chat->searchMessages(
                    $identity,
                    $orgId,
                    (string) ($query['q'] ?? ''),
                    isset($query['roomId']) && is_string($query['roomId']) ? $query['roomId'] : null,
                    $query,
                ),
                'contacts' => $chat->contacts(
                    $identity,
                    $orgId,
                    isset($query['q']) && is_string($query['q']) ? $query['q'] : null,
                    $query,
                ),
                'add_member' => $chat->addMember(
                    $identity,
                    $orgId,
                    $roomId,
                    (string) ($body['personId'] ?? ''),
                ),
                'remove_member' => $chat->removeMember(
                    $identity,
                    $orgId,
                    $roomId,
                    (string) ($body['personId'] ?? $route->getArgument('personId') ?? ''),
                ),
                'update_member' => $chat->updateMember(
                    $identity,
                    $orgId,
                    $roomId,
                    ($route->getArgument('personId') ?? ''),
                    (string) ($body['role'] ?? ''),
                ),
                'recovery_version' => $chat->recoveryVersion($identity, $orgId, $roomId),
                'transfer_ownership', 'recover_ownership' => $chat->transferOwnership(
                    $identity,
                    $orgId,
                    $roomId,
                    is_string($targetPersonId) ? $targetPersonId : '',
                    array_key_exists('ownershipRecoveryVersion', $body) ? (is_string($recovery) ? $recovery : '') : null,
                    asOrganizationAdmin: $organizationRecovery,
                ),
                'delete_room' => $chat->deleteRoom($identity, $orgId, $roomId, ($body['confirmed'] ?? null) === true),
                'leave_room' => $chat->leaveRoom($identity, $orgId, $roomId),
                default => throw new HttpError(404, 'not_found'),
            };

            $response = $responses->success($result);
            if ($request->getMethod() === 'POST' && in_array($operation, ['create_room', 'send_message'], true)) {
                return $response->withStatus(Status::CREATED);
            }
            return $response;
        } catch (HttpError $error) {
            return $responses->error($error->reason, $error->status);
        } catch (RateLimiterUnavailableException) {
            return $responses->forStatus(Status::SERVICE_UNAVAILABLE);
        }
    }
}
