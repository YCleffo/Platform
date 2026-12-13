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

## PostgreSQL Schema

The canonical tables are in the `storage` migration timeline because Media shares the Storage bucket and lifecycle:

- `media.assets` — original file metadata, owner, organization, verified MIME and SHA-256, storage key, soft-delete timestamp.
- `media.variants` — immutable derivative objects with `variant_key`, MIME, size, dimensions, duration, SHA-256, `profile`, `profile_version` and `state`.
- `media.upload_sessions` — short-lived upload reservations and staging keys.
- `media.processing_jobs` — durable canonical processing queue; one row per asset and profile.

Storage state and media state are deliberately separate:

| Field | Values | Meaning |
|---|---|---|
| `media.assets.status` | `RESERVED`, `UPLOADING`, `UPLOADED`, `PROCESSING`, `READY`, `FAILED`, `QUARANTINED`, `EXPIRED`, `CANCELLED` | Whether the verified original bytes are available. Only `READY` can be played or downloaded. |
| `media.assets.media_state` | `NONE`, `PENDING`, `PROCESSING`, `READY`, `FAILED`, `CANCELLED` | Whether derivatives have been generated. `NONE` means no processing was requested (documents and legacy rows). |

An asset can be downloaded as an original while derivatives are still processing. `media_state = READY` is set only after every required derivative has been uploaded to S3 and the database row has been verified.

`media.assets.deleted_at` is the soft-delete marker. Physical objects are removed only by the trash purge path or reconciliation after reference checks.

## Upload Lifecycle

The current Media API is a bounded backend-proxied upload, not a browser-to-S3 presigned upload:

1. `POST /api/media/uploads` reserves the asset and upload session (`RESERVED`).
2. `POST /api/media/upload/{id}` streams the request body to the Storage adapter, enforces the per-kind size limit, computes SHA-256 and verifies the stored object.
3. The asset becomes `READY` (original verified) and a canonical processing job is queued for non-document kinds.
4. `POST /api/media/{id}/confirm` accepts optional duration/dimension hints, validates the verified MIME against the kind allowlist and keeps the original metadata.
5. When a worker finishes all required variants, `media_state` becomes `READY`.

The upload endpoint never trusts the client MIME. The detected MIME (`verified_mime`) comes from `finfo`/magic bytes and must be in the kind allowlist. Client-supplied filenames are display metadata only; the physical object key is always a server-generated UUID under `objects/`.

Storage's own direct-to-S3 multipart transfers (student documents and the Windows Agent) remain owned by the Storage module. Media does not duplicate that transfer protocol.

## Processing Queue and Worker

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

Playback URLs are backend-issued HMAC tickets, not S3 credentials. A ticket binds the asset, organization, person, variant and expiry. `MediaService` currently issues playback tickets with a two-hour TTL and returns the concrete deadline as `expiresAt`.

`GET /api/media/stream/{id}` supports:

- `200 OK` full representation.
- `206 Partial Content` with `Range`, `Content-Range` and `Content-Length`.
- `HEAD` metadata.
- `416 Range Not Satisfiable` for invalid ranges.
- `401` expired or forged tickets.
- `403`/`404` for revoked or unavailable access.

The stream endpoint rechecks organization membership and asset ownership or domain access on every request, including with a valid ticket. Removing a room member cuts off access through that room immediately, both for new playback tickets and for previously issued unexpired URLs. It does not revoke ownership or access granted independently. Responses set `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, a restrictive CSP and `Content-Disposition: attachment` for documents, SVG and other non-inline types.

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
- Storage cleanup treats media originals and variants as live references. Replaced derivatives are queued in `storage.object_cleanup` and deleted only when unreferenced.
- Original objects are backed up with the SeaweedFS S3 data. Variants are reproducible from originals and the current profile version, but they are also part of the object backup. A restore is not considered verified until the metadata and object bytes are checked together.

## Docker Development

Start Core using the [root setup guide](../../README.en.md#getting-started). From the repository root:

```powershell
docker compose exec backend php yii media:check
docker compose logs -f backend-media-worker
```

The worker uses `MEDIA_*` settings from `.env.example`. `MEDIA_WORKER_ENABLED=false` disables processing; `MEDIA_WORKER_REQUIRED=true` makes `/health/ready` depend on a fresh worker heartbeat. The API health check for the worker is `php yii ops:health backend-media-worker`.

## Known Gaps

- Media upload uses the canonical backend-proxied stream; presigned browser-to-S3 upload is not implemented for Media assets.
- Media quota enforcement is not connected to Commercial entitlements.
- HEIC/HEIF, AVIF, BMP and TIFF image kinds are not accepted yet, although FFmpeg can decode several of them.
- HLS is not implemented; progressive MP4 with HTTP Range is the canonical video streaming path.
- Office documents are not converted server-side; the document viewer supports native/text/PDF/ZIP-based previews and falls back to download.
