<?php

declare(strict_types=1);

namespace App\Media\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\OrganizationInput;
use App\Api\Shared\ResponseFactory;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Auth\Application\ExternalSessionUnavailableException;
use App\Core\Client\Domain\ClientContext;
use App\Core\Organization\Application\OrganizationRepository;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaError;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Shared\Application\HttpError;
use App\Storage\Application\StorageFileAdapter;
use HttpSoft\Message\Response;
use HttpSoft\Message\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class MediaAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        MediaService $service,
        ResponseFactory $responses,
        AuthenticationService $authentication,
        OrganizationRepository $organizations,
        MediaAccessAuthorizer $authorizer,
        \App\Core\Module\Application\ModuleRepository $modules,
        ?StorageFileAdapter $storage = null,
    ): ResponseInterface {
        try {
            $operation = (string) $route->getArgument('operation');
            $id = $route->getArgument('id');
            $id = is_string($id) ? $id : null;

            $query = $request->getQueryParams();
            $identity = $request->getAttribute(AuthenticatedIdentity::ATTRIBUTE);
            $verified = null;
            if ($operation === 'stream') {
                if (!$identity instanceof AuthenticatedIdentity && $request->hasHeader('Authorization')) {
                    $identity = $authentication->authenticateBearer(
                        $request->getHeaderLine('Authorization'),
                        ClientContext::fromRequest($request),
                    );
                    if ($identity === null) {
                        throw new MediaError(401, 'auth_required');
                    }
                }
                if (isset($query['ticket'])) {
                    $verified = is_string($query['ticket']) ? MediaService::verifyTicket($query['ticket']) : null;
                    if ($verified === null || $verified['assetId'] !== $id) {
                        throw new MediaError(401, 'invalid_playback_ticket');
                    }
                    if (!$identity instanceof AuthenticatedIdentity) {
                        $identity = $authentication->sessionIdentityFor(
                            $verified['accountId'],
                            $verified['personId'],
                            $verified['sessionId'],
                        );
                    }
                    if ($identity === null || $identity->sessionId !== $verified['sessionId']
                        || $identity->accountId !== $verified['accountId'] || $identity->personId !== $verified['personId']) {
                        throw new MediaError(401, 'invalid_playback_ticket');
                    }
                }
            }

            if (!$identity instanceof AuthenticatedIdentity || $identity->personId === null) {
                throw new MediaError(401, 'auth_required');
            }
            $personId = $identity->personId;
            $organizationId = OrganizationInput::Request->resolve(
                $request,
                org: $query['org'] ?? null,
                ticket: $verified['org'] ?? null,
            );
            if (!Uuid::isValid($organizationId)) {
                throw new MediaError(400, 'invalid_organization_context');
            }
            if (!$organizations->activeMember($personId, $organizationId)
                || $modules->findByCode('media', $identity->accountId, $organizationId)?->enabled !== true) {
                throw new MediaError(403, 'access_denied');
            }
            if ($id !== null && !Uuid::isValid($id)) {
                throw new MediaError(404, 'not_found');
            }

            $scope = new MediaScope($organizationId, $identity);

            if ($operation === 'upload') {
                if ($id === null) {
                    throw new MediaError(404, 'not_found');
                }
                return $responses->success($service->upload($scope, $id, $request->getBody()));
            }

            // Range streaming operation: authorized playback with 206 Partial Content
            if ($operation === 'stream') {
                if ($id === null) {
                    throw new MediaError(404, 'not_found');
                }

                $asset = $service->playableAsset($scope, $id, $verified['variant'] ?? null, $authorizer);

                if ($storage === null) {
                    throw new MediaError(503, 'storage_unavailable');
                }

                $storageKey = (string) $asset['storageKey'];
                $mime = MediaService::baseMimeType((string) ($asset['verifiedMime'] ?? $asset['originalMime']));
                if (!preg_match('~\A[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+\z~D', $mime)) {
                    $mime = 'application/octet-stream';
                }
                $fileSize = (int) $asset['sizeBytes'];

                $response = (new Response(Status::OK))
                    ->withHeader('Content-Type', $mime)
                    ->withHeader('Content-Length', (string) $fileSize)
                    ->withHeader('Accept-Ranges', 'bytes')
                    ->withHeader('X-Content-Type-Options', 'nosniff')
                    ->withHeader('Cache-Control', 'no-store, no-transform')
                    ->withHeader('Cross-Origin-Resource-Policy', 'same-origin')
                    ->withHeader('Referrer-Policy', 'no-referrer')
                    ->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox");

                if (($request->getQueryParams()['download'] ?? '') === '1'
                    || preg_match('~\A(?:audio/|video/|image/(?:jpeg|png|gif|webp|avif|bmp)\z)~D', $mime) !== 1) {
                    $response = $response->withHeader(
                        'Content-Disposition',
                        "attachment; filename*=UTF-8''" . rawurlencode((string) ($asset['originalName'] ?? 'download')),
                    );
                }

                if ($request->getMethod() !== 'HEAD') {
                    // Without a representation validator, If-Range falls back to the full response.
                    $rangeHeader = $request->hasHeader('If-Range') ? '' : $request->getHeaderLine('Range');
                    try {
                        $range = MediaByteRange::parse($rangeHeader, $fileSize);
                    } catch (\RangeException) {
                        return $responses->withLocaleHeaders(
                            $response->withStatus(Status::RANGE_UNSATISFIABLE)
                                ->withHeader('Content-Range', "bytes */$fileSize")
                                ->withHeader('Content-Length', '0'),
                        );
                    }
                    if ($range !== null) {
                        [$start, $end] = $range;
                        $length = $end - $start + 1;
                        $rangeStream = method_exists($storage, 'openRange')
                            ? $storage->openRange($storageKey, $start, $end)
                            : self::copyRange($storage, $storageKey, $start, $length);
                        if (!is_resource($rangeStream)) {
                            throw new MediaError(503, 'stream_read_failed');
                        }
                        $response = $response->withStatus(Status::PARTIAL_CONTENT)
                            ->withHeader('Content-Range', "bytes $start-$end/$fileSize")
                            ->withHeader('Content-Length', (string) $length)
                            ->withBody(new Stream($rangeStream));
                    } else {
                        $response = $response->withBody(new Stream($storage->open($storageKey)));
                    }
                }
                return $responses->withLocaleHeaders($response);
            }

            $body = $request->getParsedBody();
            $body = is_array($body) ? $body : [];

            /** @var array<string, mixed>|null $meta */
            $meta = isset($body['metadata']) && is_array($body['metadata']) ? $body['metadata'] : null;

            $result = match ($operation) {
                'create_folder' => $service->createFolder($scope, self::folderPath($body)),
                'delete_folder' => $service->deleteFolder($scope, self::folderPath($query)),
                'reserve' => $service->reserveUpload(
                    $scope,
                    (string) ($body['kind'] ?? ''),
                    (string) ($body['name'] ?? $body['originalName'] ?? ''),
                    (string) ($body['mime'] ?? ''),
                    (int) ($body['sizeBytes'] ?? 0),
                    (string) ($body['sha256'] ?? ''),
                    array_key_exists('folderPath', $body) ? self::folderPath($body) : '',
                ),
                'confirm' => $service->confirmUpload(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                    $meta,
                ),
                'cancel' => $service->cancelUpload(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                ),
                'rename' => $service->renameAsset(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                    (string) ($body['name'] ?? $body['originalName'] ?? ''),
                ),
                'move' => $service->moveAsset(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                    self::folderPath($body),
                ),
                'copy' => $service->copyAsset(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                    array_key_exists('folderPath', $body) ? self::folderPath($body) : null,
                ),
                'reprocess' => $service->reprocess(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                ),
                'get' => (static function () use ($service, $scope, $id, $authorizer): array {
                    $targetId = $id ?? throw new MediaError(404, 'not_found');
                    $service->assertReadAccess($scope, $targetId, $authorizer);
                    return $service->asset($scope, $targetId) ?? throw new MediaError(404, 'not_found');
                })(),
                'playback' => $service->playbackUrl(
                    $scope,
                    $id ?? throw new MediaError(404, 'not_found'),
                    isset($query['variant']) && is_string($query['variant']) ? $query['variant'] : null,
                    $authorizer,
                    filter_var($query['original'] ?? false, FILTER_VALIDATE_BOOL),
                ),
                'list' => $service->listAssets($scope, $query),
                default => throw new MediaError(404, 'not_found'),
            };

            return $responses->success($result);
        } catch (ExternalSessionUnavailableException) {
            return $responses->error(ApiMessage::AUTH_LOGIN_UNAVAILABLE, httpCode: Status::SERVICE_UNAVAILABLE);
        } catch (MediaError|HttpError $error) {
            return $responses->error($error->reason, $error->status);
        }
    }

    /** @param array<array-key,mixed> $input */
    private static function folderPath(array $input): string
    {
        $path = $input['folderPath'] ?? null;
        return is_string($path) ? $path : throw new MediaError(422, 'invalid_folder_path');
    }

    /** @return resource */
    private static function copyRange(StorageFileAdapter $storage, string $key, int $start, int $length)
    {
        $full = $storage->open($key);
        $slice = fopen('php://temp', 'w+b');
        try {
            if ($slice === false) {
                throw new MediaError(503, 'temporary_storage_unavailable');
            }
            if (stream_get_meta_data($full)['seekable']) {
                if (fseek($full, $start) !== 0) {
                    throw new MediaError(503, 'stream_read_failed');
                }
            } else {
                for ($remaining = $start; $remaining > 0; $remaining -= strlen($chunk)) {
                    $chunk = fread($full, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        throw new MediaError(503, 'stream_read_failed');
                    }
                }
            }
            if (stream_copy_to_stream($full, $slice, $length) !== $length) {
                throw new MediaError(503, 'stream_read_failed');
            }
            rewind($slice);
            return $slice;
        } catch (\Throwable $error) {
            if ($slice !== false) {
                fclose($slice);
            }
            throw $error;
        } finally {
            fclose($full);
        }
    }
}
