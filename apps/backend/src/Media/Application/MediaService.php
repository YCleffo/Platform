<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Core\Internationalization\Application\TranslationService;
use App\Media\Domain\MediaKind;
use App\Media\Domain\MediaStatus;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\FileName;
use App\Storage\Application\StorageBudget;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\StorageError;
use App\Storage\Application\StorageFileAdapter;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class MediaService
{
    /** SQL alias a refers to media.assets in both Drive and permission-filtered Workspace search. */
    public const VISIBLE_IN_DRIVE = "a.deleted_at IS NULL AND a.status NOT IN ('CANCELLED', 'EXPIRED')";
    private const OWNER_FILES = 'a.organization_id = CAST(:org AS uuid) AND a.owner_person_id = CAST(:person AS uuid) AND ' . self::VISIBLE_IN_DRIVE;
    private const FOLDER_OWNER = 'organization_id = CAST(:org AS uuid) AND owner_person_id = CAST(:person AS uuid)';
    private const ASSET_FOLDER = "trim(BOTH '/' FROM COALESCE(a.metadata->>'folderPath', ''))";
    private const FOLDER_ENTRIES = 'SELECT ' . self::ASSET_FOLDER . ' AS path, false AS folder_record
        FROM media.assets a WHERE ' . self::OWNER_FILES . '
        UNION ALL SELECT folder_path, true FROM media.folders WHERE ' . self::FOLDER_OWNER;

    private const TICKET_TTL = 7200;
    private const TICKET_PREFIX = 'v4.';
    private const UPLOAD_TTL = 86400;
    private const TRASH_THUMBNAIL_MAX_BYTES = 1_048_576;

    public function __construct(
        private ConnectionInterface $db,
        private StorageBudget $capacity,
        private TranslationService $translations,
        private ?StorageFileAdapter $storage = null,
        private ?RealtimeService $realtime = null,
        private ?MediaProcessingQueue $processing = null,
        private ?MediaUploadObserver $uploads = null,
        private ?StorageCleanup $cleanup = null,
    ) {}

    public static function generateTicket(
        string $assetId,
        MediaScope $scope,
        int $ttlSeconds = self::TICKET_TTL,
        ?string $variant = null,
    ): string {
        $payload = json_encode([
            'assetId' => $assetId,
            'org' => $scope->organizationId,
            'accountId' => $scope->identity->accountId,
            'personId' => $scope->personId,
            'sessionId' => $scope->identity->sessionId,
            'exp' => time() + $ttlSeconds,
            'variant' => $variant,
        ], JSON_THROW_ON_ERROR);
        // Keep account and session identifiers out of playback URLs and access logs.
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($payload, $nonce, PlaybackKeys::load()->current);
        return self::TICKET_PREFIX . sodium_bin2base64($nonce . $box, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * @return array{assetId:string,org:string,accountId:string,personId:string,sessionId:string,variant:?string}|null
     */
    public static function verifyTicket(string $ticket): ?array
    {
        if (strlen($ticket) > 2048) {
            return null;
        }
        $current = str_starts_with($ticket, self::TICKET_PREFIX);
        if ($current) {
            $ticket = substr($ticket, strlen(self::TICKET_PREFIX));
        }
        try {
            $bytes = sodium_base642bin($ticket, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        if (strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $keys = PlaybackKeys::load();
        $key = $current ? $keys->current : $keys->previous;
        if ($key === null) {
            return null;
        }
        $payload = sodium_crypto_secretbox_open(
            substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key,
        );
        if ($payload === false) {
            return null;
        }
        $data = json_decode($payload, true);
        if (!is_array($data)
            || !isset($data['exp'], $data['assetId'], $data['org'], $data['accountId'], $data['personId'], $data['sessionId'])
            || !is_int($data['exp']) || $data['exp'] <= time()
            || !is_string($data['assetId']) || !is_string($data['org'])
            || !is_string($data['accountId']) || !is_string($data['personId'])
            || !is_string($data['sessionId'])
            || (isset($data['variant']) && !is_string($data['variant']))) {
            return null;
        }
        return [
            'assetId' => $data['assetId'],
            'org' => $data['org'],
            'accountId' => $data['accountId'],
            'personId' => $data['personId'],
            'sessionId' => $data['sessionId'],
            'variant' => $data['variant'] ?? null,
        ];
    }

    public static function baseMimeType(string $mime): string
    {
        return strtolower(trim(explode(';', $mime)[0]));
    }

    public static function isMimeAllowedForKind(MediaKind $kind, string $detectedMime, string $originalMime): bool
    {
        $allowed = $kind->allowedMimeTypes();
        $baseDetected = self::baseMimeType($detectedMime);
        $baseOriginal = self::baseMimeType($originalMime);

        $isAllowed = static fn(string $mime): bool => in_array($mime, $allowed, true)
            || ($kind === MediaKind::Document && str_starts_with($mime, 'text/'));
        if (!$isAllowed($baseOriginal)) {
            return false;
        }
        if ($isAllowed($baseDetected)) {
            return true;
        }
        // WebM audio chunks from MediaRecorder are often detected as video/webm or application/octet-stream
        if (in_array($baseDetected, ['application/octet-stream', 'video/webm'], true)
            && in_array($baseOriginal, ['audio/webm', 'video/webm'], true)) {
            return true;
        }
        if ($baseDetected === 'application/octet-stream') {
            return true;
        }
        return false;
    }

    /**
     * Apply the same tenant, ownership and sharing rules to direct reads and search batches.
     *
     * @param list<array<string,mixed>> $assets
     * @return array<string,true>
     */
    public function readableIds(MediaScope $scope, array $assets, ?MediaAccessAuthorizer $authorizer): array
    {
        $readable = [];
        $shared = [];
        foreach ($assets as $asset) {
            if ((string) $asset['organizationId'] !== $scope->organizationId || ($asset['deletedAt'] ?? null) !== null) {
                continue;
            }
            $id = (string) $asset['id'];
            if ((string) $asset['ownerPersonId'] === $scope->personId) {
                $readable[$id] = true;
            } else {
                $shared[$id] = (string) $asset['storageKey'];
            }
        }
        if ($shared !== [] && $authorizer !== null) {
            $readable += array_intersect_key($authorizer->readableAssets($scope, $shared), $shared);
        }
        return $readable;
    }

    /**
     * Resolves an asset row by ID across organizations and verifies tenant isolation + domain ACL.
     *
     * @return array<string, mixed>
     */
    public function assertReadAccess(
        MediaScope $scope,
        string $assetId,
        ?MediaAccessAuthorizer $authorizer = null,
    ): array {
        $asset = $this->db->createCommand(
            'SELECT a.id::text, a.owner_person_id::text AS "ownerPersonId", a.organization_id::text AS "organizationId",
                    a.kind, a.original_name AS "originalName",
                    a.status, a.verified_mime AS "verifiedMime", a.original_mime AS "originalMime",
                    a.size_bytes AS "sizeBytes", a.storage_key::text AS "storageKey",
                    a.duration_seconds AS "durationSeconds", a.deleted_at::text AS "deletedAt",
                    a.media_state AS "mediaState", a.media_error AS "mediaError",
                    a.processed_at::text AS "processedAt"
             FROM media.assets a
             WHERE a.id = CAST(:id AS uuid)',
            [':id' => $assetId],
        )->queryOne();

        if (!is_array($asset) || ($asset['deletedAt'] ?? null) !== null) {
            throw new MediaError(404, 'not_found');
        }
        if (!isset($this->readableIds($scope, [$asset], $authorizer)[(string) $asset['id']])) {
            throw new MediaError(403, 'access_denied');
        }
        return $asset;
    }

    /**
     * Reserves an upload slot, verifies size limits and MIME allowlists, and returns the canonical upload URL.
     *
     * @return array{id: string, assetId: string, uploadUrl: string, playbackUrl: string, expiresAt: string}
     */
    public function reserveUpload(
        MediaScope $scope,
        string $kind,
        string $name,
        string $mime,
        int $sizeBytes,
        string $sha256,
        string $folderPath = '',
    ): array {
        $mediaKind = MediaKind::tryFrom($kind) ?? throw new MediaError(422, 'invalid_kind');

        if ($sizeBytes <= 0 || $sizeBytes > $mediaKind->maxSizeBytes()) {
            throw new MediaError(422, 'size_exceeded');
        }

        if (!preg_match('/^[0-9a-f]{64}$/i', $sha256)) {
            throw new MediaError(422, 'invalid_checksum');
        }

        $cleanedName = preg_replace('/[^\w\.\-\s]/u', '', trim($name));
        if ($cleanedName === '') {
            $cleanedName = 'media_' . $mediaKind->value;
        }

        $baseMime = self::baseMimeType($mime);
        $allowedMimes = $mediaKind->allowedMimeTypes();
        if (!in_array($baseMime, $allowedMimes, true)) {
            throw new MediaError(422, 'unsupported_mime_type');
        }

        $folder = self::normalizeFolderPath($folderPath);
        return $this->db->transaction(function () use ($scope, $mediaKind, $cleanedName, $baseMime, $sizeBytes, $sha256, $folder): array {
            $this->capacity->assertGrowth($sizeBytes);
            $storageKey = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
            $stagingKey = sprintf('staging/%s/%s/%s', $scope->organizationId, $scope->personId, $storageKey);
            $tokenHash = hash('sha256', $stagingKey . microtime(true) . random_bytes(16));
            $expiresAt = (new DateTimeImmutable('+' . self::UPLOAD_TTL . ' seconds'))->format('Y-m-d\TH:i:s.uP');

            $asset = $this->db->createCommand(
                'INSERT INTO media.assets(
                    organization_id, owner_person_id, owner_account_id,
                    kind, original_name, original_mime, size_bytes, sha256,
                    storage_key, status, metadata
                ) VALUES (
                    CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid),
                    :kind, :name, :mime, :size, :sha256,
                    CAST(:storageKey AS uuid), :status, CAST(:metadata AS jsonb)
                ) RETURNING id::text, storage_key::text AS "storageKey"',
                [
                    ':org' => $scope->organizationId,
                    ':person' => $scope->personId,
                    ':account' => $scope->identity->accountId,
                    ':kind' => $mediaKind->value,
                    ':name' => $cleanedName,
                    ':mime' => $baseMime,
                    ':size' => $sizeBytes,
                    ':sha256' => strtolower($sha256),
                    ':storageKey' => $storageKey,
                    ':status' => MediaStatus::Reserved->value,
                    ':metadata' => $folder === '' ? '{}' : json_encode(['folderPath' => $folder], JSON_THROW_ON_ERROR),
                ],
            )->queryOne();

            if (!is_array($asset)) {
                throw new MediaError(500, 'database_error');
            }

            $assetId = (string) $asset['id'];

            $this->db->createCommand(
                'INSERT INTO media.upload_sessions(asset_id, staging_key, token_hash, expires_at)
                VALUES (CAST(:assetId AS uuid), :stagingKey, :tokenHash, CAST(:expiresAt AS timestamptz))',
                [
                    ':assetId' => $assetId,
                    ':stagingKey' => $stagingKey,
                    ':tokenHash' => $tokenHash,
                    ':expiresAt' => $expiresAt,
                ],
            )->execute();

            $ticket = self::generateTicket($assetId, $scope);

            return [
                'id' => $assetId,
                'assetId' => $assetId,
                'uploadUrl' => '/api/media/upload/' . $assetId,
                'playbackUrl' => sprintf('/api/media/stream/%s?ticket=%s', $assetId, $ticket),
                'expiresAt' => $expiresAt,
            ];
        });
    }

    /** @return array{id:string,status:string,sizeBytes:int,sha256:string,verifiedMime:string} */
    public function upload(MediaScope $scope, string $id, \Psr\Http\Message\StreamInterface $bodyStream): array
    {
        if ($this->storage === null) {
            throw new MediaError(503, 'storage_unavailable');
        }

        $asset = $this->db->createCommand(
            'SELECT a.id::text, a.kind, a.size_bytes, a.sha256, a.original_mime, a.status,
                    a.storage_key::text AS storage_key, s.expires_at
             FROM media.assets a
             LEFT JOIN media.upload_sessions s ON s.asset_id = a.id
             WHERE a.id = CAST(:id AS uuid)
               AND a.organization_id = CAST(:org AS uuid)
               AND a.owner_person_id = CAST(:person AS uuid)',
            [':id' => $id, ':org' => $scope->organizationId, ':person' => $scope->personId],
        )->queryOne();

        if (!is_array($asset)) {
            throw new MediaError(404, 'not_found');
        }
        if ($asset['status'] === MediaStatus::Ready->value) {
            throw new MediaError(409, 'already_ready');
        }
        if ($asset['status'] === MediaStatus::Cancelled->value) {
            throw new MediaError(409, 'upload_cancelled');
        }
        if ($asset['status'] === MediaStatus::Expired->value) {
            throw new MediaError(409, 'session_expired');
        }

        if ($asset['expires_at'] === null) {
            throw new MediaError(409, 'session_expired');
        }
        $expiresTs = strtotime((string) $asset['expires_at']);
        if ($expiresTs !== false && time() > $expiresTs) {
            throw new MediaError(409, 'session_expired');
        }

        $temp = fopen('php://temp', 'w+b');
        if ($temp === false) {
            throw new MediaError(503, 'temporary_storage_unavailable');
        }
        try {
            $bodyStream->rewind();
            $totalBytes = 0;
            $hashContext = hash_init('sha256');
            $sample = '';
            while (!$bodyStream->eof()) {
                $chunk = $bodyStream->read(65536);
                $chunkLen = strlen($chunk);
                if ($chunkLen === 0 && !$bodyStream->eof()) {
                    throw new MediaError(503, 'storage_read_failed');
                }
                $totalBytes += $chunkLen;
                if ($totalBytes > ((int) $asset['size_bytes'] + 1048576)) {
                    throw new MediaError(413, 'size_exceeded');
                }
                if (strlen($sample) < 2048) {
                    $sample .= substr($chunk, 0, 2048 - strlen($sample));
                }
                hash_update($hashContext, $chunk);
                if (fwrite($temp, $chunk) !== $chunkLen) {
                    throw new MediaError(503, 'temporary_storage_unavailable');
                }
            }
            $actualSha256 = hash_final($hashContext);
            $verifiedMime = self::verifyUpload($asset, $totalBytes, $actualSha256, $sample);
            rewind($temp);
            $this->storage->write((string) $asset['storage_key'], $temp);
            if (!$this->storage->exists((string) $asset['storage_key'])) {
                throw new MediaError(503, 'storage_write_failed');
            }
        } finally {
            fclose($temp);
        }
        $this->completeDirectUpload($scope, $id, $verifiedMime, (string) $asset['storage_key'], $totalBytes);
        return ['id' => $id, 'status' => MediaStatus::Ready->value, 'sizeBytes' => $totalBytes,
            'sha256' => $actualSha256, 'verifiedMime' => $verifiedMime];
    }

    /** @param array<array-key,mixed> $asset */
    private static function verifyUpload(array $asset, int $actualBytes, string $actualSha256, string $sample): string
    {
        if ($actualBytes !== (int) $asset['size_bytes']) {
            throw new MediaError(422, 'size_mismatch');
        }
        if (strtolower($actualSha256) !== strtolower((string) $asset['sha256'])) {
            throw new MediaError(422, 'checksum_mismatch');
        }

        $originalMime = (string) $asset['original_mime'];
        $probeMime = $sample === '' ? false : (new \finfo(FILEINFO_MIME_TYPE))->buffer($sample);
        $detectedMime = is_string($probeMime) && $probeMime !== '' ? $probeMime : $originalMime;
        $mediaKind = MediaKind::tryFrom((string) $asset['kind']);
        if ($mediaKind !== null && !self::isMimeAllowedForKind($mediaKind, $detectedMime, $originalMime)) {
            throw new MediaError(422, 'unsupported_mime_type');
        }

        return $detectedMime === 'application/octet-stream'
            ? self::baseMimeType($originalMime)
            : self::baseMimeType($detectedMime);
    }

    /**
     * Confirms that binary upload completed into storage, validates metadata, and transitions status.
     *
     * @param array<string,mixed>|null $metadata
     * @return array<string,mixed>
     */
    public function confirmUpload(
        MediaScope $scope,
        string $assetId,
        ?array $metadata = null,
    ): array {
        return $this->db->transaction(function () use ($scope, $assetId, $metadata): array {
            $asset = $this->db->createCommand(
                'SELECT id::text, status, kind, original_mime, size_bytes, sha256, storage_key::text AS "storageKey",
                        owner_account_id::text AS "ownerAccountId",
                        deleted_at::text AS "deletedAt"
                FROM media.assets
                WHERE id = CAST(:id AS uuid)
                AND organization_id = CAST(:org AS uuid)
                AND owner_person_id = CAST(:person AS uuid)',
                [
                    ':id' => $assetId,
                    ':org' => $scope->organizationId,
                    ':person' => $scope->personId,
                ],
            )->queryOne();

            if (!is_array($asset) || ($asset['deletedAt'] ?? null) !== null) {
                throw new MediaError(404, 'not_found');
            }

            if ($asset['status'] === MediaStatus::Cancelled->value) {
                throw new MediaError(409, 'upload_cancelled');
            }
            if ($asset['status'] === MediaStatus::Expired->value) {
                throw new MediaError(409, 'session_expired_or_invalid');
            }

            $ready = $asset['status'] === MediaStatus::Ready->value;
            if (!$ready) {
                $session = $this->db->createCommand(
                    'SELECT expires_at FROM media.upload_sessions
                     WHERE asset_id = CAST(:id AS uuid) AND expires_at > statement_timestamp()',
                    [':id' => $assetId],
                )->queryOne();
                if (!is_array($session)) {
                    throw new MediaError(409, 'session_expired_or_invalid');
                }
            }

            // Placement belongs to reservation and explicit moves. Late confirmations
            // from older clients can still carry the original folder.
            $metadata ??= [];
            unset($metadata['folderPath']);
            if (isset($metadata['sha256']) && (!is_string($metadata['sha256'])
                || strtolower($metadata['sha256']) !== strtolower((string) $asset['sha256']))) {
                throw new MediaError(422, 'checksum_mismatch');
            }
            if (isset($metadata['sizeBytes']) && $metadata['sizeBytes'] !== (int) $asset['size_bytes']) {
                throw new MediaError(422, 'size_mismatch');
            }
            if ($this->storage === null) {
                throw new MediaError(503, 'storage_unavailable');
            }
            // Direct upload writes only the UUID reserved for this asset. The final
            // object may already exist after an interrupted metadata transaction.
            $storageKey = (string) $asset['storageKey'];
            if (!$this->storage->exists($storageKey)) {
                throw new MediaError(422, 'storage_object_missing');
            }
            $duration = isset($metadata['durationSeconds']) && is_numeric($metadata['durationSeconds'])
                ? (float) $metadata['durationSeconds']
                : null;
            $width = isset($metadata['width']) && is_int($metadata['width']) ? $metadata['width'] : null;
            $height = isset($metadata['height']) && is_int($metadata['height']) ? $metadata['height'] : null;
            $codec = isset($metadata['codec']) && is_string($metadata['codec']) ? $metadata['codec'] : null;
            if ($ready) {
                if ($duration !== null || $width !== null || $height !== null || $codec !== null) {
                    $this->db->createCommand(
                        'UPDATE media.assets SET
                            duration_seconds = COALESCE(duration_seconds, :duration),
                            width = COALESCE(width, :width),
                            height = COALESCE(height, :height),
                            codec = COALESCE(codec, :codec),
                            updated_at = now()
                         WHERE id = CAST(:id AS uuid) AND deleted_at IS NULL
                           AND ((duration_seconds IS NULL AND CAST(:duration AS numeric) IS NOT NULL)
                            OR (width IS NULL AND CAST(:width AS int) IS NOT NULL)
                            OR (height IS NULL AND CAST(:height AS int) IS NOT NULL)
                            OR (codec IS NULL AND CAST(:codec AS text) IS NOT NULL))',
                        [
                            ':id' => $assetId,
                            ':duration' => $duration,
                            ':width' => $width,
                            ':height' => $height,
                            ':codec' => $codec,
                        ],
                    )->execute();
                }
                return $this->asset($scope, $assetId) ?? throw new MediaError(500, 'database_error');
            }

            // Verify size, checksum and MIME before recovering an incomplete upload.
            $stream = $this->storage->open($storageKey);
            $actualBytes = 0;
            $hashCtx = hash_init('sha256');
            $sample = '';
            try {
                while (!feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false || ($chunk === '' && !feof($stream))) {
                        throw new MediaError(503, 'storage_read_failed');
                    }
                    if (strlen($sample) < 2048) {
                        $sample .= substr($chunk, 0, 2048 - strlen($sample));
                    }
                    $actualBytes += strlen($chunk);
                    hash_update($hashCtx, $chunk);
                }
            } finally {
                fclose($stream);
            }
            $actualSha256 = hash_final($hashCtx);

            $verifiedMime = self::verifyUpload($asset, $actualBytes, $actualSha256, $sample);
            $this->capacity->assertPublication($storageKey, $actualBytes);

            $affected = $this->db->createCommand(
                'UPDATE media.assets SET
                    status = :status,
                    verified_mime = :verifiedMime,
                    duration_seconds = :duration,
                    width = :width,
                    height = :height,
                    codec = :codec,
                    metadata = metadata || CAST(:meta AS jsonb),
                    updated_at = now()
                WHERE id = CAST(:id AS uuid)
                  AND deleted_at IS NULL AND status IN (:reserved, :uploading, :uploaded, :processing)',
                [
                    ':id' => $assetId,
                    ':status' => MediaStatus::Ready->value,
                    ':verifiedMime' => $verifiedMime,
                    ':duration' => $duration,
                    ':width' => $width,
                    ':height' => $height,
                    ':codec' => $codec,
                    ':meta' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
                    ':reserved' => MediaStatus::Reserved->value,
                    ':uploading' => MediaStatus::Uploading->value,
                    ':uploaded' => MediaStatus::Uploaded->value,
                    ':processing' => MediaStatus::Processing->value,
                ],
            )->execute();

            if ($affected === 0) {
                throw new MediaError(409, 'already_ready');
            }

            $this->uploadReady($scope, $assetId, (string) $asset['ownerAccountId']);
            return $this->asset($scope, $assetId) ?? throw new MediaError(500, 'database_error');
        });
    }

    /** Locks the asset before its owner links a background operation to it. */
    public function ownedUploadStatus(MediaScope $scope, string $assetId): ?MediaStatus
    {
        $status = $this->db->createCommand(
            'SELECT status FROM media.assets
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
               AND owner_person_id = CAST(:person AS uuid) AND owner_account_id = CAST(:account AS uuid)
               AND deleted_at IS NULL FOR UPDATE',
            [
                ':id' => $assetId, ':org' => $scope->organizationId,
                ':person' => $scope->personId, ':account' => $scope->identity->accountId,
            ],
        )->queryScalar();
        return is_string($status) ? MediaStatus::from($status) : null;
    }

    /** The caller has verified the binary and stored it at the reserved key. */
    private function completeDirectUpload(MediaScope $scope, string $assetId, string $verifiedMime, string $storageKey, int $bytes): void
    {
        $this->db->transaction(function () use ($scope, $assetId, $verifiedMime, $storageKey, $bytes): void {
            $this->capacity->assertPublication($storageKey, $bytes);
            $owner = $this->db->createCommand(
                'UPDATE media.assets
                 SET status = :ready, verified_mime = :mime, updated_at = now()
                 WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND owner_person_id = CAST(:person AS uuid) AND deleted_at IS NULL
                   AND status IN (:reserved, :uploading, :uploaded, :processing)
                 RETURNING owner_account_id::text',
                [
                    ':ready' => MediaStatus::Ready->value, ':mime' => $verifiedMime,
                    ':id' => $assetId, ':org' => $scope->organizationId, ':person' => $scope->personId,
                    ':reserved' => MediaStatus::Reserved->value,
                    ':uploading' => MediaStatus::Uploading->value,
                    ':uploaded' => MediaStatus::Uploaded->value,
                    ':processing' => MediaStatus::Processing->value,
                ],
            )->queryScalar();
            if (!is_string($owner)) {
                throw new MediaError(409, 'already_ready');
            }
            $this->uploadReady($scope, $assetId, $owner);
        });
    }

    private function uploadReady(MediaScope $scope, string $assetId, string $owner): void
    {
        $this->db->createCommand(
            'DELETE FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid)',
            [':id' => $assetId],
        )->execute();

        $this->processing?->enqueue($assetId);
        $this->uploads?->settled($assetId, $scope->organizationId, $owner, $scope->personId, MediaStatus::Ready);
        $this->realtime?->publish(
            organizationId: $scope->organizationId,
            channel: 'user:' . $scope->personId,
            eventType: 'media.asset.ready',
            payload: ['assetId' => $assetId],
            actorAccountId: $scope->identity->accountId,
            targetPersonIds: [$scope->personId],
            aggregateType: 'media.asset',
            aggregateId: $assetId,
        );
    }

    /**
     * Cancels an upload, notifies observers in the same transaction, then removes unreferenced binaries.
     *
     * @return array{id: string, status: string, cancelled: bool, purgedKeys: list<string>}
     */
    public function cancelUpload(MediaScope $scope, string $assetId): array
    {
        if (!\App\Api\Shared\Uuid::isAny($assetId)) {
            throw new MediaError(422, 'invalid_uuid');
        }
        $cleanup = $this->cleanup ?? throw new MediaError(503, 'storage_unavailable');
        /** @var list<string> $keys */
        $keys = $this->db->transaction(function () use ($scope, $assetId, $cleanup): array {
            $asset = $this->db->createCommand(
                'SELECT id::text, organization_id::text AS "organizationId", owner_person_id::text AS "ownerPersonId",
                        owner_account_id::text AS "ownerAccountId",
                        status, storage_key::text AS "storageKey", deleted_at::text AS "deletedAt"
                 FROM media.assets
                 WHERE id = CAST(:id AS uuid)
                 FOR UPDATE',
                [':id' => $assetId],
            )->queryOne();

            if (!is_array($asset) || ($asset['deletedAt'] ?? null) !== null) {
                throw new MediaError(404, 'not_found');
            }
            if (strcasecmp((string) $asset['organizationId'], $scope->organizationId) !== 0
                || strcasecmp((string) $asset['ownerPersonId'], $scope->personId) !== 0) {
                throw new MediaError(403, 'access_denied');
            }
            if ($asset['status'] === MediaStatus::Ready->value) {
                throw new MediaError(409, 'already_ready');
            }


            if ($asset['status'] !== MediaStatus::Cancelled->value) {
                $this->db->createCommand(
                    "UPDATE media.assets
                     SET status = :cancelled, failure_code = 'cancelled_by_user', updated_at = now()
                     WHERE id = CAST(:id AS uuid)",
                    [':cancelled' => MediaStatus::Cancelled->value, ':id' => $assetId],
                )->execute();
            }

            /** @var list<string> $stagingKeys */
            $stagingKeys = $this->db->createCommand(
                'DELETE FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid) RETURNING staging_key',
                [':id' => $assetId],
            )->queryColumn();
            $keys = [(string) $asset['storageKey'], ...$stagingKeys];
            $cleanup->queue($keys);

            $this->uploads?->settled(
                $assetId,
                $scope->organizationId,
                (string) $asset['ownerAccountId'],
                $scope->personId,
                MediaStatus::Cancelled,
            );

            return $keys;
        });

        return [
            'id' => $assetId,
            'status' => MediaStatus::Cancelled->value,
            'cancelled' => true,
            'purgedKeys' => $cleanup->deleteQueued($keys),
        ];
    }

    /**
     * Resolves asset metadata by ID within organization scope.
     *
     * @return array<string,mixed>|null
     */
    public function asset(MediaScope $scope, string $assetId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT a.id::text, a.kind, a.original_name AS "originalName",
                a.original_mime AS "originalMime", a.verified_mime AS "verifiedMime",
                a.size_bytes AS "sizeBytes", a.sha256,
                a.duration_seconds AS "durationSeconds", a.width, a.height, a.codec,
                a.status, a.media_state AS "mediaState", a.media_error AS "mediaError",
                a.media_profile_version AS "mediaProfileVersion", a.processed_at::text AS "processedAt",
                CASE WHEN a.owner_person_id = CAST(:person AS uuid) THEN a.metadata
                     ELSE a.metadata - \'folderPath\' END AS metadata, a.created_at::text AS "createdAt", a.updated_at::text AS "updatedAt"
            FROM media.assets a
            WHERE a.id = CAST(:id AS uuid)
            AND a.organization_id = CAST(:org AS uuid)
            AND a.deleted_at IS NULL',
            [
                ':id' => $assetId,
                ':org' => $scope->organizationId,
                ':person' => $scope->personId,
            ],
        )->queryOne();

        if (!is_array($row)) {
            return null;
        }

        $row['sizeBytes'] = (int) $row['sizeBytes'];
        $row['durationSeconds'] = $row['durationSeconds'] !== null ? (float) $row['durationSeconds'] : null;
        $row['width'] = $row['width'] !== null ? (int) $row['width'] : null;
        $row['height'] = $row['height'] !== null ? (int) $row['height'] : null;
        $row['mediaProfileVersion'] = (int) $row['mediaProfileVersion'];
        if (is_string($row['metadata'])) {
            $row['metadata'] = json_decode($row['metadata'], true) ?? [];
        }

        $variants = $this->db->createCommand(
            'SELECT variant_key AS "variantKey", mime_type AS "mimeType", size_bytes AS "sizeBytes",
                width, height, duration_seconds AS "durationSeconds", metadata, profile,
                profile_version AS "profileVersion", sha256, state
            FROM media.variants WHERE asset_id = CAST(:id AS uuid) AND state = \'READY\'
            ORDER BY variant_key',
            [':id' => $assetId],
        )->queryAll();

        $variantUrls = [];
        $row['variants'] = array_map(function (array $v) use ($assetId, $scope, &$variantUrls): array {
            $v['sizeBytes'] = (int) $v['sizeBytes'];
            $v['width'] = $v['width'] !== null ? (int) $v['width'] : null;
            $v['height'] = $v['height'] !== null ? (int) $v['height'] : null;
            $v['durationSeconds'] = $v['durationSeconds'] !== null ? (float) $v['durationSeconds'] : null;
            $v['profileVersion'] = (int) $v['profileVersion'];
            if (is_string($v['metadata'])) {
                $v['metadata'] = json_decode($v['metadata'], true) ?? [];
            }
            $key = (string) $v['variantKey'];
            $url = '/api/media/stream/' . $assetId . '?ticket=' . self::generateTicket(
                $assetId,
                $scope,
                self::TICKET_TTL,
                $key,
            );
            $variantUrls[$key] = $url;
            $v['url'] = $url;
            return $v;
        }, $variants);
        $row['thumbnailUrl'] = $variantUrls['thumbnail'] ?? null;
        $row['previewUrl'] = $variantUrls['preview'] ?? null;
        $row['playbackVariantUrl'] = $variantUrls['playback'] ?? null;
        $row['waveformUrl'] = $variantUrls['waveform'] ?? null;

        return $row;
    }

    /**
     * Resolves a processed thumbnail after the caller authorizes access to the trash entry.
     *
     * @return array{stream:resource,mime:string,sizeBytes:int}|null
     */
    public function openTrashedThumbnail(string $organizationId, string $ownerPersonId, string $assetId): ?array
    {
        $row = $this->trashedThumbnails($organizationId, $ownerPersonId, [$assetId])[$assetId] ?? null;
        if ($row === null || $this->storage === null) {
            return null;
        }
        try {
            $stream = $this->storage->open((string) $row['storageKey']);
        } catch (StorageError $error) {
            if ($error->reason === 'object_missing') {
                return null;
            }
            throw $error;
        }
        return [
            'stream' => $stream,
            'mime' => (string) $row['mime'],
            'sizeBytes' => (int) $row['sizeBytes'],
        ];
    }

    /**
     * @param list<string> $assetIds
     * @return list<string>
     */
    public function availableTrashedThumbnails(string $organizationId, string $ownerPersonId, array $assetIds): array
    {
        return array_keys($this->trashedThumbnails($organizationId, $ownerPersonId, $assetIds));
    }

    /**
     * @param list<string> $assetIds
     * @return array<string, array<string, mixed>>
     */
    private function trashedThumbnails(string $organizationId, string $ownerPersonId, array $assetIds): array
    {
        if ($this->storage === null || $assetIds === []) {
            return [];
        }
        $rows = $this->db->createCommand(
            "SELECT a.id::text AS \"assetId\", v.storage_key::text AS \"storageKey\",
                    v.mime_type AS mime, v.size_bytes AS \"sizeBytes\"
             FROM media.variants v JOIN media.assets a ON a.id = v.asset_id
             WHERE a.id = ANY(CAST(:assets AS uuid[])) AND a.organization_id = CAST(:org AS uuid)
               AND a.owner_person_id = CAST(:owner AS uuid)
               AND a.deleted_at IS NOT NULL AND a.status = 'READY'
               AND v.variant_key = 'thumbnail' AND v.state = 'READY'
               AND v.mime_type IN ('image/jpeg', 'image/png', 'image/webp')
               AND v.size_bytes BETWEEN 1 AND :maxSize",
            [':assets' => '{' . implode(',', $assetIds) . '}', ':org' => $organizationId, ':owner' => $ownerPersonId, ':maxSize' => self::TRASH_THUMBNAIL_MAX_BYTES],
        )->queryAll();
        $thumbnails = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $thumbnails[(string) $row['assetId']] = $row;
        }
        return $thumbnails;
    }

    /**
     * Returns secure playback credentials / URL.
     *
     * @return array<string, mixed>
     */
    public function playbackUrl(
        MediaScope $scope,
        string $assetId,
        ?string $variant = null,
        ?MediaAccessAuthorizer $authorizer = null,
        bool $original = false,
    ): array {
        if ($original) {
            $variant = null;
        }
        $asset = $this->playableAsset($scope, $assetId, $variant, $authorizer, $original);
        $ticketVariant = $original ? 'original' : $variant;
        $ticket = self::generateTicket($assetId, $scope, self::TICKET_TTL, $ticketVariant);
        $expiresAt = (new DateTimeImmutable('+' . self::TICKET_TTL . ' seconds'))->format(DATE_ATOM);

        return [
            'url' => sprintf('/api/media/stream/%s?ticket=%s', $assetId, $ticket),
            'mime' => (string) ($asset['verifiedMime'] ?? $asset['originalMime']),
            'durationSeconds' => $asset['durationSeconds'] !== null ? (float) $asset['durationSeconds'] : null,
            'expiresAt' => $expiresAt,
            'mediaState' => $asset['mediaState'] ?? 'NONE',
            'variant' => $ticketVariant,
        ];
    }

    /** @return array<string, mixed> */
    public function playableAsset(
        MediaScope $scope,
        string $assetId,
        ?string $variant,
        ?MediaAccessAuthorizer $authorizer,
        bool $original = false,
    ): array {
        if ($variant === 'original') {
            $variant = null;
            $original = true;
        }
        $asset = $this->assertReadAccess($scope, $assetId, $authorizer);
        if ($asset['status'] !== MediaStatus::Ready->value) {
            throw new MediaError(404, 'media_not_ready');
        }
        if (!$original && $variant === null && in_array((string) ($asset['kind'] ?? ''), ['audio', 'voice', 'video', 'video_note'], true)) {
            $prepared = $this->db->createCommand(
                "SELECT 1 FROM media.variants
                 WHERE asset_id = CAST(:id AS uuid) AND variant_key = 'playback' AND state = 'READY'",
                [':id' => $assetId],
            )->queryScalar();
            if (in_array($prepared, [true, 't', '1', 1], true)) {
                $variant = 'playback';
            }
        }
        if ($variant === null) {
            return $asset;
        }

        $row = $this->db->createCommand(
            "SELECT storage_key::text AS \"storageKey\", mime_type AS \"verifiedMime\",
                size_bytes AS \"sizeBytes\", duration_seconds AS \"durationSeconds\"
            FROM media.variants
            WHERE asset_id = CAST(:id AS uuid) AND variant_key = :variant AND state = 'READY'",
            [':id' => $assetId, ':variant' => $variant],
        )->queryOne();
        if (!is_array($row)) {
            throw new MediaError(404, 'not_found');
        }
        return array_replace($asset, $row);
    }

    /** @return array{folderPath:string} */
    public function createFolder(MediaScope $scope, string $folderPath): array
    {
        $path = self::normalizeFolderPath($folderPath, allowRoot: false);
        $this->db->createCommand(
            'INSERT INTO media.folders(organization_id, owner_person_id, folder_path)
             VALUES(CAST(:org AS uuid), CAST(:person AS uuid), :path)
             ON CONFLICT (organization_id, owner_person_id, folder_path) DO NOTHING',
            [':org' => $scope->organizationId, ':person' => $scope->personId, ':path' => $path],
        )->execute();
        return ['folderPath' => $path];
    }

    /** @return array{folderPath:string} */
    public function deleteFolder(MediaScope $scope, string $folderPath): array
    {
        $path = self::normalizeFolderPath($folderPath, allowRoot: false);
        $entries = self::FOLDER_ENTRIES;
        $owner = self::FOLDER_OWNER;
        // Test the same paths that listing exposes and delete only the explicit
        // folder record in a single snapshot. Descendants are never removed.
        $state = $this->db->createCommand(
            "WITH occupied AS (
                 SELECT EXISTS (
                     SELECT 1 FROM ({$entries}) entries
                     WHERE (NOT folder_record AND path = :path) OR starts_with(path, :prefix)
                 ) AS busy
             ), removed AS (
                 DELETE FROM media.folders WHERE {$owner} AND folder_path = :path
                     AND NOT (SELECT busy FROM occupied) RETURNING folder_path
             )
             SELECT CASE WHEN busy THEN 'occupied' WHEN EXISTS(SELECT 1 FROM removed) THEN 'deleted' ELSE 'absent' END
             FROM occupied",
            [':org' => $scope->organizationId, ':person' => $scope->personId, ':path' => $path, ':prefix' => $path . '/'],
        )->queryScalar();
        if ($state === 'occupied') {
            throw new MediaError(409, 'folder_not_empty');
        }
        if ($state !== 'deleted' && $state !== 'absent') {
            throw new MediaError(500, 'database_error');
        }
        return ['folderPath' => $path];
    }

    /**
     * The directory selector is optional. Without it, retain the flat media feed.
     * @param array<array-key, mixed> $query Raw PSR-7 query parameters.
     * @return array{items: list<array<string,mixed>>, limit: int, offset: int, total: int, fileCount: int, totalBytes: int, folders: list<string>}
     */
    public function listAssets(MediaScope $scope, array $query = []): array
    {
        foreach ($query as $key => $_) {
            if (!is_string($key)) {
                throw new MediaError(422, 'invalid_input');
            }
        }
        $search = $query['q'] ?? '';
        $folder = $query['folder'] ?? null;
        $kind = $query['kind'] ?? null;
        if (!is_string($search) || ($folder !== null && !is_string($folder)) || ($kind !== null && !is_string($kind))) {
            throw new MediaError(422, 'invalid_input');
        }
        $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        $search = trim($search);
        if ($limit === false || $offset === false || mb_strlen($search) > 500) {
            throw new MediaError(422, 'invalid_input');
        }
        $order = match ($query['sort'] ?? 'createdAt') {
            'createdAt' => 'a.created_at',
            'date' => 'COALESCE(a.updated_at, a.created_at)',
            'name' => 'lower(a.original_name)',
            'size' => 'a.size_bytes',
            'kind' => 'a.kind',
            default => throw new MediaError(422, 'invalid_input'),
        };
        $direction = match ($query['direction'] ?? 'desc') {
            'asc' => 'ASC',
            'desc' => 'DESC',
            default => throw new MediaError(422, 'invalid_input'),
        };
        $owner = self::OWNER_FILES;
        $scopeParams = [':org' => $scope->organizationId, ':person' => $scope->personId];
        $path = self::ASSET_FOLDER;
        $params = $scopeParams;
        $filters = ['TRUE'];
        $folders = [];
        if ($folder !== null) {
            $folder = self::normalizeFolderPath($folder);
            $prefix = $folder === '' ? '' : $folder . '/';
            $entries = self::FOLDER_ENTRIES;
            $folders = array_map(static fn(array $row): string => (string) $row['name'], $this->db->createCommand(
                "SELECT DISTINCT split_part(substr(path, char_length(:prefix) + 1), '/', 1) AS name
                 FROM ({$entries}) entries WHERE starts_with(path, :prefix)
                  AND char_length(path) > char_length(:prefix) ORDER BY name",
                [...$scopeParams, ':prefix' => $prefix],
            )->queryAll());
            if ($search === '') {
                $filters[] = "{$path} = :folder";
                $params[':folder'] = $folder;
            }
        }
        if ($search !== '') {
            $filters[] = 'strpos(lower(a.original_name), lower(:needle)) > 0';
            $params[':needle'] = $search;
        }
        if ($kind !== null) {
            $filters[] = match ($folder !== null ? $kind : null) {
                'audio' => "a.kind IN ('audio', 'voice')",
                'video' => "a.kind IN ('video', 'video_note')",
                default => 'a.kind = :kind',
            };
            if ($folder === null || !in_array($kind, ['audio', 'video'], true)) {
                $params[':kind'] = $kind;
            }
        }
        $match = implode(' AND ', $filters);
        $counts = $this->db->createCommand(
            "SELECT count(*) AS files, COALESCE(sum(a.size_bytes), 0) AS bytes, count(*) FILTER (WHERE {$match}) AS matches
             FROM media.assets a WHERE {$owner}",
            $params,
        )->queryOne();
        if ($counts === null) {
            throw new MediaError(500, 'database_error');
        }

        $rows = $this->db->createCommand(
            "SELECT a.id::text, a.kind, a.original_name AS \"originalName\",
                a.original_mime AS \"originalMime\", a.verified_mime AS \"verifiedMime\",
                a.size_bytes AS \"sizeBytes\", a.sha256, a.duration_seconds AS \"durationSeconds\",
                a.width, a.height, a.codec, a.status, a.media_state AS \"mediaState\",
                a.media_error AS \"mediaError\", a.processed_at::text AS \"processedAt\", a.metadata,
                a.created_at::text AS \"createdAt\", a.updated_at::text AS \"updatedAt\"
            FROM media.assets a
            WHERE {$owner} AND {$match}
            ORDER BY {$order} {$direction}, a.id {$direction}
            LIMIT :limit OFFSET :offset",
            [...$params, ':limit' => $limit, ':offset' => $offset],
        )->queryAll();

        /** @var list<array<string, mixed>> $items */
        $items = array_map(static function (array $r): array {
            $r['sizeBytes'] = (int) $r['sizeBytes'];
            $r['durationSeconds'] = $r['durationSeconds'] !== null ? (float) $r['durationSeconds'] : null;
            $r['width'] = $r['width'] !== null ? (int) $r['width'] : null;
            $r['height'] = $r['height'] !== null ? (int) $r['height'] : null;
            $rawMeta = $r['metadata'] ?? null;
            if (is_string($rawMeta)) {
                $decoded = json_decode($rawMeta, true);
                $r['metadata'] = is_array($decoded) ? $decoded : [];
            } elseif (!is_array($rawMeta)) {
                $r['metadata'] = [];
            }
            return $r;
        }, $rows);

        $ids = array_values(array_filter(array_map(
            static fn(array $item): string => (string) ($item['id'] ?? ''),
            $items,
        ), static fn(string $id): bool => $id !== ''));
        $variantUrls = [];
        if ($ids !== []) {
            $variantRows = $this->db->createCommand(
                "SELECT asset_id::text AS \"assetId\", variant_key AS \"variantKey\"
                 FROM media.variants
                 WHERE asset_id = ANY(CAST(:ids AS uuid[])) AND state = 'READY'
                   AND variant_key IN ('thumbnail', 'preview', 'playback', 'waveform')",
                [':ids' => '{' . implode(',', $ids) . '}'],
            )->queryAll();
            foreach ($variantRows as $variant) {
                $assetId = (string) $variant['assetId'];
                $variantKey = (string) $variant['variantKey'];
                $variantUrls[$assetId][$variantKey] = '/api/media/stream/' . $assetId . '?ticket=' . self::generateTicket(
                    $assetId,
                    $scope,
                    self::TICKET_TTL,
                    $variantKey,
                );
            }
        }
        foreach ($items as &$item) {
            $id = (string) $item['id'];
            $item['thumbnailUrl'] = $variantUrls[$id]['thumbnail'] ?? null;
            $item['previewUrl'] = $variantUrls[$id]['preview'] ?? null;
            $item['playbackVariantUrl'] = $variantUrls[$id]['playback'] ?? null;
            $item['waveformUrl'] = $variantUrls[$id]['waveform'] ?? null;
        }
        unset($item);

        return [
            'items' => $items,
            'limit' => $limit,
            'offset' => $offset,
            'total' => (int) $counts['matches'],
            'fileCount' => (int) $counts['files'],
            'totalBytes' => (int) $counts['bytes'],
            'folders' => $folders,
        ];
    }

    /**
     * Queues a fresh canonical processing pass for an owned, verified asset.
     *
     * @return array<string, mixed>
     */
    public function reprocess(MediaScope $scope, string $assetId): array
    {
        if (!\App\Api\Shared\Uuid::isAny($assetId)) {
            throw new MediaError(422, 'invalid_uuid');
        }
        $asset = $this->asset($scope, $assetId);
        if ($asset === null) {
            throw new MediaError(404, 'not_found');
        }
        $owner = $this->db->createCommand(
            "SELECT 1 FROM media.assets
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
               AND owner_person_id = CAST(:person AS uuid) AND deleted_at IS NULL",
            [':id' => $assetId, ':org' => $scope->organizationId, ':person' => $scope->personId],
        )->queryScalar();
        if ($owner === false) {
            throw new MediaError(403, 'access_denied');
        }
        if (($asset['kind'] ?? '') === 'document') {
            throw new MediaError(422, 'not_media');
        }
        if (($asset['status'] ?? '') !== MediaStatus::Ready->value) {
            throw new MediaError(409, 'media_not_ready');
        }
        $this->processing?->enqueue($assetId, true);
        return $this->asset($scope, $assetId) ?? throw new MediaError(404, 'not_found');
    }

    /**
     * Renames an owned media asset.
     *
     * @return array<string, mixed>
     */
    public function renameAsset(MediaScope $scope, string $assetId, string $newName): array
    {
        $cleanName = trim($newName);
        if ($cleanName === '' || mb_strlen($cleanName) > 255) {
            throw new MediaError(422, 'invalid_name');
        }
        $cleanName = str_replace(['/', '\\', "\0"], '_', $cleanName);

        $updated = $this->db->createCommand(
            "UPDATE media.assets
             SET original_name = :name, updated_at = now()
             WHERE id = CAST(:id AS uuid)
               AND organization_id = CAST(:org AS uuid)
               AND owner_person_id = CAST(:person AS uuid)
               AND deleted_at IS NULL
               AND status <> 'CANCELLED'",
            [
                ':name' => $cleanName,
                ':id' => $assetId,
                ':org' => $scope->organizationId,
                ':person' => $scope->personId,
            ],
        )->execute();

        if ($updated === 0) {
            throw new MediaError(404, 'not_found');
        }

        return $this->asset($scope, $assetId) ?? throw new MediaError(404, 'not_found');
    }

    /**
     * Moves an owned media asset into a virtual folder path stored in metadata.
     *
     * @return array<string, mixed>
     */
    public function moveAsset(MediaScope $scope, string $assetId, string $folderPath): array
    {
        $normalized = self::normalizeFolderPath($folderPath);
        $owner = self::OWNER_FILES;
        $metadata = "CASE WHEN jsonb_typeof(a.metadata) = 'object' THEN a.metadata ELSE '{}'::jsonb END";
        $folder = self::ASSET_FOLDER;
        $owned = $this->db->createCommand(
            "WITH owned AS (
                SELECT a.id, {$folder} AS folder FROM media.assets a
                WHERE a.id = CAST(:id AS uuid) AND {$owner} FOR UPDATE
             ), moved AS (
                UPDATE media.assets a SET
                    metadata = CASE WHEN CAST(:path AS text) = '' THEN ({$metadata}) - 'folderPath'
                        ELSE ({$metadata}) || jsonb_build_object('folderPath', CAST(:path AS text)) END,
                    updated_at = now()
                FROM owned WHERE a.id = owned.id AND owned.folder <> CAST(:path AS text)
             )
             SELECT id FROM owned",
            [':id' => $assetId, ':org' => $scope->organizationId, ':person' => $scope->personId, ':path' => $normalized],
        )->queryScalar();
        if (!is_string($owned)) {
            if ($this->asset($scope, $assetId) === null) {
                throw new MediaError(404, 'not_found');
            }
            throw new MediaError(403, 'access_denied');
        }

        return $this->asset($scope, $assetId) ?? throw new MediaError(404, 'not_found');
    }

    /**
     * Creates an owned copy with a separate physical object.
     *
     * @return array<string, mixed>
     */
    public function copyAsset(MediaScope $scope, string $assetId, ?string $targetFolderPath = null): array
    {
        $source = $this->copySource($scope, $assetId, false);
        $normalized = $targetFolderPath === null ? null : self::normalizeFolderPath($targetFolderPath);
        $cleanup = $this->cleanup ?? throw new MediaError(503, 'storage_unavailable');
        $newStorageKey = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $nested = $this->db->getTransaction() !== null;
        // Commit the fallback cleanup before S3. An interrupted copy never becomes a visible asset.
        $this->db->transaction(function () use ($source, $newStorageKey, $cleanup, $nested): void {
            $this->capacity->assertGrowth((int) $source['sizeBytes']);
            if ($nested) {
                throw new \LogicException('Drive copy requires an independent transaction.');
            }
            $cleanup->queue([$newStorageKey], self::UPLOAD_TTL);
        });
        $this->copyBinary((string) $source['storageKey'], $newStorageKey);
        return $this->db->transaction(function () use ($scope, $assetId, $source, $normalized, $cleanup, $newStorageKey): array {
            // Quota and ownership may have changed while the network transfer was in flight.
            $this->capacity->assertGrowth((int) $source['sizeBytes']);
            $row = $this->copySource($scope, $assetId, true);
            if ($row['storageKey'] !== $source['storageKey'] || $row['sha256'] !== $source['sha256']
                || $row['sizeBytes'] !== $source['sizeBytes']) {
                throw new MediaError(409, 'checksum_mismatch');
            }
            if (!$cleanup->claimPendingWrite($newStorageKey)) {
                throw new MediaError(409, 'session_expired_or_invalid');
            }
            return $this->publishCopy($scope, $row, $normalized, $newStorageKey);
        });
    }

    /** @return array<string, mixed> */
    private function copySource(MediaScope $scope, string $assetId, bool $lock): array
    {
        $row = $this->db->createCommand(
            "SELECT id::text, kind, original_name AS \"originalName\", original_mime AS \"originalMime\",
                    verified_mime AS \"verifiedMime\", size_bytes AS \"sizeBytes\", sha256,
                    storage_key::text AS \"storageKey\", duration_seconds AS \"durationSeconds\",
                    width, height, codec, status, metadata
             FROM media.assets
             WHERE id = CAST(:id AS uuid)
               AND organization_id = CAST(:org AS uuid)
               AND owner_person_id = CAST(:person AS uuid)
               AND deleted_at IS NULL
               AND status = 'READY'" . ($lock ? ' FOR SHARE' : ''),
            [
                ':id' => $assetId,
                ':org' => $scope->organizationId,
                ':person' => $scope->personId,
            ],
        )->queryOne();

        if (!is_array($row)) {
            throw new MediaError(404, 'not_found');
        }

        /** @var array<string,mixed> $row */
        return $row;
    }

    private function copyBinary(string $sourceStorageKey, string $newStorageKey): void
    {
        if ($this->storage instanceof \App\Storage\Application\StorageObjectAdapter) {
            $this->storage->copy($sourceStorageKey, $newStorageKey);
        } elseif ($this->storage !== null) {
            $stream = $this->storage->open($sourceStorageKey);
            try {
                $this->storage->write($newStorageKey, $stream);
            } finally {
                fclose($stream);
            }
        } else {
            throw new MediaError(503, 'storage_unavailable');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function publishCopy(MediaScope $scope, array $row, ?string $normalized, string $newStorageKey): array
    {
        $newId = \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
        $origName = (string) $row['originalName'];
        $suffix = ' (' . $this->translations->forAccount('media.file.copy', $scope->identity->locale) . ')';
        $copyName = FileName::withSuffix($origName, $suffix, 255) ?? $origName;

        $rawCopyMeta = $row['metadata'] ?? null;
        $metadata = is_string($rawCopyMeta)
            ? (json_decode($rawCopyMeta, true) ?: [])
            : (is_array($rawCopyMeta) ? $rawCopyMeta : []);
        if (!is_array($metadata)) {
            $metadata = [];
        }
        if ($normalized !== null) {
            if ($normalized === '') {
                unset($metadata['folderPath']);
            } else {
                $metadata['folderPath'] = $normalized;
            }
        }

        $this->db->createCommand(
            'INSERT INTO media.assets(
                id, organization_id, owner_account_id, owner_person_id, kind,
                original_name, original_mime, verified_mime, size_bytes, sha256,
                storage_key, duration_seconds, width, height, codec, status, metadata
             ) VALUES (
                CAST(:id AS uuid), CAST(:org AS uuid), CAST(:acc AS uuid), CAST(:person AS uuid), :kind,
                :origName, :origMime, :verMime, :sizeBytes, :sha256,
                CAST(:storageKey AS uuid), :duration, :width, :height, :codec, :status, CAST(:meta AS jsonb)
             )',
            [
                ':id' => $newId,
                ':org' => $scope->organizationId,
                ':acc' => $scope->identity->accountId,
                ':person' => $scope->personId,
                ':kind' => (string) $row['kind'],
                ':origName' => $copyName,
                ':origMime' => (string) $row['originalMime'],
                ':verMime' => $row['verifiedMime'],
                ':sizeBytes' => (int) $row['sizeBytes'],
                ':sha256' => (string) $row['sha256'],
                ':storageKey' => $newStorageKey,
                ':duration' => $row['durationSeconds'],
                ':width' => $row['width'],
                ':height' => $row['height'],
                ':codec' => $row['codec'],
                ':status' => MediaStatus::Ready->value,
                ':meta' => json_encode($metadata, JSON_THROW_ON_ERROR),
            ],
        )->execute();

        $this->processing?->enqueue($newId);

        return $this->asset($scope, $newId) ?? throw new MediaError(404, 'not_found');
    }

    private static function normalizeFolderPath(string $rawPath, bool $allowRoot = true): string
    {
        if (preg_match('/\p{Cc}/u', $rawPath) !== 0) {
            throw new MediaError(422, 'invalid_folder_path');
        }
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $rawPath)) as $part) {
            if ($part === '') {
                continue;
            }
            $segment = preg_replace('/^\s+|\s+$/u', '', $part);
            if ($segment === '.') {
                continue;
            }
            if ($segment === null || $segment === '..' || preg_match('/^[\p{Z}\p{Cf}]*$/u', $segment) !== 0) {
                throw new MediaError(422, 'invalid_folder_path');
            }
            $segments[] = $segment;
        }
        $normalized = implode('/', $segments);
        if ((!$allowRoot && $normalized === '') || mb_strlen($normalized) > 500) {
            throw new MediaError(422, 'invalid_folder_path');
        }
        return $normalized;
    }
}
