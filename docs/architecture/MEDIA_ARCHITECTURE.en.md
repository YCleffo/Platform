# Media Engine — Storage, Processing and Playback

[Русский](MEDIA_ARCHITECTURE.md) · English

**Status:** implemented in PLATFORM_26_R6
**Depends on:** Core identity and organizations, Storage (`StorageFileAdapter`), SeaweedFS S3, PostgreSQL, the Realtime outbox, the Docker runtime

---

## Responsibilities

The Media module owns metadata and derivatives for uploaded digital assets. The original bytes and every derivative live in the same private SeaweedFS bucket that Storage uses. PostgreSQL stores only metadata, ownership, references and processing state.

```
Platform API / Messenger / Cloud Drive / Education
                    │
                    ▼
          MediaService (authorization, lifecycle)
                    │
        ┌───────────┴────────────┐
        ▼                        ▼
 PostgreSQL metadata      StorageFileAdapter
 (media.* schema)                │
                                 ▼
                       SeaweedFS S3 bucket
                                 ▲
                                 │
                       Media Worker (FFmpeg)
                                 ▲
                                 │
                    media.processing_jobs
```

Modules reference `media.assets.id`; they do not create a second file store, a second player or their own transcoding path.

Every `/api/media` operation requires the `media` module. Drive, chat attachments and voice messages depend on it, so it is enabled by default. The migration also enables it on upgraded installations where an administrator never changed its state. An explicit switch-off is kept.

## PostgreSQL Schema

The canonical tables are in the `storage` migration timeline because Media shares the Storage bucket and lifecycle:

- `media.assets` — original file metadata, owner, organization, verified MIME and SHA-256, storage key, soft-delete timestamp.
- `media.variants` — immutable derivative objects with `variant_key`, MIME, size, dimensions, duration, SHA-256, `profile`, `profile_version` and `state`.
- `media.upload_sessions` — short-lived upload reservations and staging keys.
- `media.folders` — explicitly saved Drive folders. Migration `008_media_folders.sql` adds the composite key `(organization_id, owner_person_id, folder_path)` and a canonical path constraint. Existing files and their paths remain unchanged.
- `media.processing_jobs` — durable canonical processing queue; one row per asset and profile.

Storage state and media state are deliberately separate:

| Field | Values | Meaning |
|---|---|---|
| `media.assets.status` | `RESERVED`, `UPLOADING`, `UPLOADED`, `PROCESSING`, `READY`, `FAILED`, `QUARANTINED`, `EXPIRED`, `CANCELLED` | Whether the verified original bytes are available. Only `READY` can be played or downloaded. |
| `media.assets.media_state` | `NONE`, `PENDING`, `PROCESSING`, `READY`, `FAILED`, `CANCELLED` | Whether derivatives have been generated. `NONE` means no processing was requested (documents and legacy rows). |

An asset can be downloaded as an original while derivatives are still processing. `media_state = READY` is set only after every required derivative has been uploaded to S3 and the database row has been verified.

`media.assets.deleted_at` marks soft deletion. Storage removes physical objects after checking references.

## Upload Lifecycle

The Media API accepts bounded uploads through the application server.

1. `POST /api/media/reserve` reserves an asset and upload session for 24 hours in the `RESERVED` state. An optional top-level `folderPath` in the JSON body sets the Drive folder immediately. Files default to the root.
2. `POST /api/media/upload/{id}` streams the request body to the Storage adapter, enforces the per-kind size limit, computes SHA-256 and verifies the stored object.
3. The asset becomes `READY` (original verified) and a canonical processing job is queued for non-document kinds.
4. An optional `POST /api/media/{id}/confirm` fills missing duration, dimensions and codec. After an interruption between writing the bytes and committing the metadata, it verifies the object at the reserved UUID and completes the upload. A missing object returns `422 storage_object_missing` and keeps a valid reservation. Size and checksum mismatches return `422 size_mismatch` and `422 checksum_mismatch` respectively. The server ignores `metadata.folderPath` so a delayed retry preserves a subsequent move.
5. When a worker finishes all required variants, `media_state` becomes `READY`.

The upload endpoint never trusts the client MIME. The detected MIME (`verified_mime`) comes from `finfo`/magic bytes and must be in the kind allowlist. Client-supplied filenames are display metadata only; the physical object key is always a server-generated UUID under `objects/`.

Storage's own direct-to-S3 multipart transfers (student documents and the Windows Agent) remain owned by the Storage module. Media does not duplicate that transfer protocol.

For `media.account`, Core evaluates the configured erasure policy. The `delete` handler selects only files owned by the subject, including trashed files. Chat removes the corresponding attachments while preserving peer captions. Open timelines receive `chat.message.updated` with `attachmentErased=true` or `chat.message.deleted` for a message with no remaining text.

Permanent trash cleanup and approved erasure share `MediaAssetPurger`. Core erasure queues original, variant and staging objects for Storage in the same transaction as the data changes and the item's `subject_deleted_at` receipt. Rollback preserves files. Retrying the item leaves later uploads alone. After commit Storage checks remaining references and deletes only unused objects.

## Drive folders

Drive adds a copy suffix before the extension in the caller’s account language. For names over 255 characters, Drive shortens the stem of the copy. If the extension leaves no room for the suffix, Drive preserves the original name. Copying never renames the source.

The [Media API](../../contracts/openapi/media.yaml) derives ownership from the current session and checks active membership in the selected organization. The preferred header is `X-Platform-Organization`. Personal folders are isolated by person and organization. A recipient of a shared file sees only authorized metadata, with `metadata.folderPath` omitted.

- `GET /api/media?folder=/` lists root folders. For a selected path, `folders` combines distinct immediate child names from saved folders and visible file paths. File pagination and filters leave this list unchanged. Omitting `folder` returns a flat feed with an empty `folders` array. A `q` search covers all of the owner's folders.
- `POST /api/media/folders` with `{"folderPath":"Art/Album"}` saves a named folder even when empty. Parent folders are inferred from the path. Explicitly saved folders remain after the last file moves out.
- `DELETE /api/media/folders?folderPath=Art%2FAlbum` removes only an empty folder. A visible file anywhere under that path or any saved descendant folder causes `409 folder_not_empty`. Files, descendants and Trash remain unchanged. Both operations return `200` and a normalized path in `data.folderPath` on success. Repeating a create or deleting an already absent empty folder yields the same result.
- Reservations, `/move`, `/copy` and folder operations share the same case-sensitive `folderPath` rules. Backslashes become `/`. Normalization removes outer and repeated separators, `.` segments and whitespace around each segment. A `..` segment, control characters, a whitespace-only segment or more than 500 characters after normalization causes `422 invalid_folder_path`. An empty string and `/` denote the root, which cannot be created or removed. A copy with no path keeps the current folder.
- Call `copyAsset` outside an enclosing transaction. After the preliminary quota check, Storage schedules cleanup of the new key after the upload session lifetime (24 hours). The network copy runs without holding the installation lock. A short publication transaction rechecks quota, source ownership and object version, withdraws the pending cleanup and publishes the copy. On failure the unpublished key remains queued for normal reference-checked cleanup.

Folders contribute no file bytes or file counts. Drive listings, totals, folder occupancy checks and [Workspace](WORKSPACE_ARCHITECTURE.en.md) search exclude deleted files and `CANCELLED` or `EXPIRED` uploads. Search totals include all authorized matches before the result window is applied.

The `workspace.export` contributor includes `drive_folder` records with `organizationId`, `folderPath` and `createdAt`. The existing `workspace.account` erasure removes the subject's saved folders through Media in the same transaction. Replaying a command with the same identifier preserves folders created later. Files and their paths follow their own lifecycle.

## Processing Queue and Worker

Moving an original to the trash cancels unfinished processing and sets `media_state` to `CANCELLED` in the same transaction. Restoring the original requeues interrupted processing. Completed variants remain intact. A stale worker cannot start or cancel another worker’s job.

`media.processing_jobs` is the only Media queue. It is a PostgreSQL lease queue:

- Claim uses `FOR UPDATE SKIP LOCKED`.
- A worker owns the job through `worker_id` and a renewable `lease_expires_at`.
- Expired leases are reclaimable; a stale worker cannot publish results because completion updates require the same owner and a running state.
- Transient FFmpeg/storage failures retry with exponential backoff (30 s, 60 s, 120 s, ...).
- Permanent failures and exhausted attempts set the job and `media_state` to `FAILED`.
- `media:cleanup` closes exhausted or abandoned jobs and expires abandoned upload sessions.
- Reprocessing is queued through `POST /api/media/{id}/reprocess` or `php yii media:process-jobs --asset=<uuid>`.
- Drive offers retry to the owner of a media file with `status=READY` and `mediaState=FAILED`. Only a successful enqueue changes the asset to `PENDING`. Repeated requests preserve the state of a running job.

The worker is `backend-media-worker` in `compose.yaml`. It runs the same backend image and mounts no Docker socket. Realtime events are written to the existing outbox:

- `media.processing.started`
- `media.processing.completed`
- `media.processing.failed`

## Processing Profiles

`App\Media\Domain\MediaProfile` defines profile version `1` (`canonical`). Variants record both the profile and its version so an old derivative is distinguishable after a profile change.

| Variant key | Source | Output | When |
|---|---|---|---|
| `thumbnail` | image | WebP, max 480 px | every image |
| `thumbnail` | video / video note | JPEG poster, max 480×480 box | every video |
| `preview` | image | WebP, max 1600 px | image longer than 1600 px or original larger than 1.5 MB |
| `playback` | video / video note | MP4 H.264 + AAC, max 1920×1080, `+faststart` | original is not browser-compatible |
| `playback` | audio / voice | M4A AAC 128 kbps | original is not browser-compatible |
| `waveform` | audio / voice | JSON peaks derived from decoded mono PCM | every audio and voice asset |

Compatible originals are not re-encoded: MP4 with H.264/AAC, WebM with VP8/VP9/AV1 + Opus/Vorbis, MP3, AAC/M4A, OGG/Opus, WAV/PCM are served directly. Matroska (`.mkv`) is transcoded even when its codecs are browser-compatible, unless the verified MIME is `video/webm`.

The original is never overwritten. Variants are immutable S3 objects; replacing one writes a new key and queues the old key for reconciliation. Re-running a contribution for the same source SHA-256 and profile version is a no-op.

## FFprobe and FFmpeg Runtime

FFprobe provides structured JSON metadata: container, duration, bitrate, video/audio codecs, dimensions, frame rate, pixel format, sample rate, channels, rotation and subtitle streams. The probe is stored in `media.assets.probe` and normalized columns.

FFmpeg is installed in the backend Docker image (`docker/Dockerfile`, Debian package from the pinned FrankenPHP base) and is available to API and worker containers. `php yii media:check` verifies FFmpeg, FFprobe and the required `libx264`, `aac` and `libwebp` encoders.

Safety properties:

- Arguments are passed as an array through `proc_open` with `bypass_shell`; user values never become shell syntax.
- Input is a private temporary file downloaded from S3, not a URL. `-protocol_whitelist file` blocks network protocols.
- Each process has a wall-clock timeout, bounded captured output and bounded output file size.
- Input size, duration, pixel count and stream count are checked from server configuration before decoding.
- Workers run with dropped capabilities, `no-new-privileges`, a PID limit, memory/CPU limits and a size-limited `/tmp` tmpfs.
- Every job uses a private 0700 temporary directory that is deleted in `finally`, including failures and stale-result discards.

## Download, Streaming and Access

In the browser, `useControlledMediaElement` registers audio, video and video notes with the shared player, handles keyboard controls and forwards playback events. `useMediaRecorder` manages microphone and camera access, the timer and the preview URL. Cancelling a recording also stops streams granted after the recorder closes.

Clients send the organization UUID in `X-Platform-Organization`. The API also accepts `X-Education-Organization`, the `org` and `organizationId` query parameters and the JSON field `organizationId`. A playback ticket supplies its organization. All explicit nonempty values must agree. A mismatch returns `400 conflicting_organization_context`.

`GET /api/media/{id}/playback` returns a private URL and `expiresAt`. The opaque ticket lasts up to two hours and binds the asset, variant, organization, person, account and Core session. Treat this URL as a temporary credential. Clients may also use a Bearer token and organization directly. If both credentials are supplied they must identify the same session.

On ticket expiry or playback failure the shared player automatically requests a fresh URL at most once per playback attempt. If the source request returns `401`, `403`, `404` or `410`, the player stops and releases the previous URL. Changing the session or organization clears the queue and closes the file viewer. A late response cannot resume playback.

`GET /api/media/stream/{id}` returns `200 OK` or `206 Partial Content` with `Content-Range` and `Content-Length`. `HEAD` returns only headers. Every request, including each byte range, rechecks the session, membership and asset access. Checking a ticket does not extend the session or record a visit. Invalid ranges return `416`, invalid tickets or inactive sessions return `401`, and unavailable assets return `403` or `404`. If external session verification is temporarily unavailable the server returns `503` without any file data. The client keeps its session for a retry.

Access through chat requires `chat.use`, active room membership and a visible message. Removing a member or revoking permission closes that route for previously issued URLs as well. Ownership and independent access grants are checked separately. Homework files follow Education's download rules. Family profiles can access only permitted materials for a confirmed child. Student submission files remain private from parents. Search uses the same Media authorization port.

Responses set `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, a restrictive CSP and `Content-Disposition: attachment` for documents, SVG and other non-inline types.

Student Documents uses its own Storage transfer and versioning flow. A Messenger attachment is a separate Media asset published to a room. Matching bytes across the two do not share ownership or imply any access to the original private document.

The API never exposes physical object keys. `GET /api/media/{id}` and `GET /api/media` return derivative URLs, media state and processing error codes, not storage keys.

## Supported Formats

Verified upload MIME allowlist by kind:

| Kind | Accepted MIME | Derivatives actually verified |
|---|---|---|
| `image` | JPEG, PNG, WebP, GIF | WebP thumbnail; WebP preview for large images. Animated GIF originals play; derivatives use the first frame. SVG is rejected for new uploads; legacy SVG rows are download-only and never decoded or rendered inline. HEIC/HEIF, AVIF, BMP and TIFF are not accepted by the current kind allowlist. |
| `audio` | MP3, OGG, WebM, WAV, FLAC, AAC, M4A | Waveform JSON; M4A AAC playback variant when the original is not browser-compatible. |
| `voice` | OGG, WebM, M4A, AAC, WAV, MP3 | Same as audio. |
| `video` | MP4, WebM, MOV, MKV | JPEG poster; MP4 H.264/AAC playback when needed. |
| `video_note` | MP4, WebM, MOV | JPEG poster; MP4 H.264/AAC playback when needed. |
| `document` | PDF, plain text, CSV, JSON, JavaScript, XML, YAML, ZIP, DOC/DOCX, XLSX, PPTX and generic binary | No Media derivatives. Preview capability is decided by the frontend viewer; unsupported types are download-only. |

Formats outside this table are not claimed as previewable. `application/octet-stream` documents are stored and downloadable but are not automatically rendered.

## Security Boundaries

- Upload authorization is checked server-side against the organization and owner; confirmed MIME must match the kind allowlist.
- Download, thumbnail, preview and every derivative use the same asset ACL. There is no public variant bypass.
- SVG and HTML are never rendered in the application origin; stream responses force an attachment for them.
- Processing input is untrusted. FFmpeg has no network access, no user-selected filters/protocols/paths and cannot write outside its temporary directory.
- Object keys are server-generated UUIDs. Display-name changes do not move objects.
- Physical deletion is reference-checked by Storage cleanup against `media.assets`, `media.variants` and Storage references.

## Quotas

Media currently enforces per-kind single-file limits and upload-session expiry. Organization/user storage quotas are not integrated into the Media API yet; the Storage module has its own quota model for student document spaces. A commercial entitlement key for Media quota has not been defined, so no artificial Media tariff was introduced.

## Maintenance and Recovery

- `php yii media:process-jobs` runs the worker loop; `--once`, `--limit`, `--asset` and `--enqueue-missing` are available for controlled operations.
- `php yii media:cleanup` expires abandoned upload sessions and closes exhausted jobs. The scheduler runs it hourly (`MEDIA_CLEANUP_*`).
- `php yii media:check` verifies the runtime binaries and encoders.
- When an upload is cancelled or Trash is purged, Storage queues the affected keys in `storage.object_cleanup` in the metadata transaction. Physical deletion may proceed after commit. Replaced derivatives, expired originals and staging objects from expired uploads have a one-hour grace period.
- [Storage](../operations/STORAGE_02.en.md) checks references to originals, derivatives, staging objects, versions and active transfers, including references in installed modules. An abandoned upload's own original row releases its key only for `CANCELLED` with `cancelled_by_user` or `EXPIRED` with `upload_expired`. A live reference protects the object. If a check or removal is unavailable, `php yii storage:cleanup` retries queued work.
- Original objects are backed up with the SeaweedFS S3 data. Variants are reproducible from originals and the current profile version, but they are also part of the object backup. A restore is not considered verified until the metadata and object bytes are checked together.

## Docker Development

Start Core using the [root setup guide](../../README.en.md#getting-started). From the repository root:

```powershell
docker compose exec backend php yii media:check
docker compose logs -f backend-media-worker
```

In local Compose, `MEDIA_WORKER_ENABLED=false` disables processing. The `media:process-jobs --once` command records `disabled` and exits immediately. A supervised process waits for shutdown without claiming jobs. With `MEDIA_WORKER_REQUIRED=true`, Core readiness requires an enabled worker with a fresh heartbeat. The production [Compose configuration](../operations/ENVIRONMENT.en.md) enforces both flags. Check the worker with `php yii ops:health backend-media-worker`.

## Known Gaps

- Media upload uses the canonical backend-proxied stream; presigned browser-to-S3 upload is not implemented for Media assets.
- Media quota enforcement is not connected to Commercial entitlements.
- HEIC/HEIF, AVIF, BMP and TIFF image kinds are not accepted yet, although FFmpeg can decode several of them.
- HLS is not implemented; progressive MP4 with HTTP Range is the canonical video streaming path.
- Office documents are not converted server-side; the document viewer supports native/text/PDF/ZIP-based previews and falls back to download.
