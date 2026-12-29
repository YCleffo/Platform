# Transport, browser and secret handling

[Русский](SECURITY_HARDENING.md) · English

## Browser and TLS boundary

Platform uses HTTPS for JSON requests and responses. The browser and application process the data in plaintext.

```text
Plaintext data in browser memory
    ↓
TLS encryption
    ↓
HTTPS transport
    ↓
TLS termination
    ↓
Server application
```

TLS protects data in transit. Users can inspect requests and responses in their own browser and DevTools. Do not add a custom JavaScript encryption layer, Base64 obfuscation or a proprietary transport protocol.

## Requirements for production transport

The example production deployment routes requests as follows.

```text
Internet
    ↓
HTTPS :443
    ↓
TLS reverse proxy / Caddy
    ↓
Host loopback 127.0.0.1
    ↓
Core :8080 / Commercial :8090 / Realtime :8084
```

The [production override](../../compose.prod.yaml) removes published PostgreSQL and Redis ports, puts Mailpit in the `dev-only` profile and limits CPU, memory and process counts. The [host Caddy example](../../infra/proxy/Caddyfile.example) serves the SPA and uses the loopback ports from [base Compose](../../compose.yaml). It routes `/api/control*` to Commercial, `/ws*` to Realtime and other `/api*` and `/health*` requests to Core. It returns 404 for `/metrics`, `/health/isolation` and `/api/health/isolation`. The `/livekit/rtc*` route carries signaling on `LIVEKIT_SIGNAL_PORT` (default 7880). The [S3 example](../../infra/s3/Caddyfile.example) uses a separate HTTPS host and `127.0.0.1:8333`.

Update the proxy upstreams if you change the ports. Keep internal HTTP off the public network. Reserve port 80 for redirects and ACME. Configure certificate renewal and TLS 1.2/1.3 on the external proxy.

The example sends this HSTS header on the production host.

```http
Strict-Transport-Security: max-age=31536000; includeSubDomains
```

HSTS is not applied to localhost. Local development continues to work via `http://localhost:8080`.

The example sets `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `X-Frame-Options: DENY`, `Cross-Origin-Opener-Policy: same-origin` and `Cross-Origin-Resource-Policy: same-origin` for the SPA. `Permissions-Policy` allows same-origin use of the camera, microphone, display capture and speaker selection. The CSP allows same-origin scripts, `wasm-unsafe-eval` for PDF.js, inline Vue styles and the configured public S3 origin for images, media and network requests. Inline scripts are blocked. The separate `/metrics-frame.html` document has its own policy for approved analytics sources.

The example proxy limits request bodies to `6MB` by default, `12MB` for Education upload paths and `MAX_UPLOAD_SIZE` (default `10GB`) for streaming uploads. Application limits apply independently. Files under `/assets/*` are immutable for one year. The SPA document uses `no-cache`.

## Verification of production configuration

With `APP_ENV=prod`, [ProductionConfigGuard](../../apps/backend/src/Shared/Application/ProductionConfigGuard.php) rejects an enabled `APP_DEBUG` and requires `AUTH_TOTP_ENCRYPTION_KEY`, `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` and either `DB_PASSWORD` or `DB_PASSWORD_FILE`. It rejects markers such as `CHANGE_ME`, `REPLACE_ME`, `TODO` and `EXAMPLE_ONLY` in the secrets it checks. Errors identify the variable without its value.

`CALLS_MEDIA_PROVIDER=livekit` requires `LIVEKIT_API_KEY` and `LIVEKIT_API_SECRET`. `WEB_PUSH_ENABLED=1` requires `WEB_PUSH_VAPID_SUBJECT`, `WEB_PUSH_VAPID_PUBLIC_KEY` and `WEB_PUSH_VAPID_PRIVATE_KEY`. With Media installed, [Core configuration](../../apps/backend/config/common/params.php) also validates a separate `MEDIA_PLAYBACK_KEY`. It must be a Base64 encoding of 32 bytes and differ from the TOTP key.

Verify `REALTIME_ALLOWED_ORIGINS`, `TRUSTED_PROXIES`, `AUTH_PUBLIC_BASE_URL` and S3 access via `S3_ACCESS_KEY_ID` and `S3_SECRET_ACCESS_KEY` separately. These values fall outside the unconditional PHP startup checks. The production Compose configuration requires the Redis password. See [environment settings](../operations/ENVIRONMENT.en.md).

## API Headers and Caching

The [Core middleware](../../apps/backend/src/Api/Shared/SecurityHeadersMiddleware.php) sets `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `X-Frame-Options: DENY` and a restrictive CSP. It also sets `Cache-Control: no-store` and `Pragma: no-cache` for `/api/auth` and `/api/core`, including subpaths.

The [request body limit](../../apps/backend/src/Api/Shared/RequestSizeLimitMiddleware.php) defaults to 5 MiB. Multipart POST requests to `/api/education/files` and student or teacher homework upload routes have a 12 MiB limit for the whole form. For a stream of unknown size the middleware reads at most one byte beyond the limit and returns 413 on overflow. Streaming `PUT /api/storage/files`, `PUT /api/device-agent/storage/file` and `POST /api/media/upload/*` check size while reading and skip the shared buffer.

`/health/live` does not contact dependencies. `/health/ready` checks the database schema, Redis and the freshness of enabled worker heartbeats. Check S3 separately with `/health/storage`. A storage outage alone does not trigger a restart of Core.

## Errors and Logging

Unhandled errors return a localized `http.internal_error` without exception messages, SQL, stack traces, paths or environment values. The logger receives the stable error code and exception type. It omits the `Throwable` object, message, arguments and request body.

The request body is not logged by default. Never log `Authorization`, `Cookie`, `Set-Cookie`, passwords, raw access, refresh, activation, or reset tokens, SMTP or database credentials, security stamps, or the device fingerprint secret. If HTTP access logs are added, exclude or mask sensitive fields and keep only the request ID, method, route name, status, duration, permitted account ID, IP, User-Agent, and stable error code.

## Test artifacts

Codeception may save failed response bodies, including one-time tokens, in `tests/_output`. Treat this directory as temporary and sensitive. Git, Docker images and the project archive exclude it. Keep test sources, configuration and fixtures in the project.

## Browser client contract

Do not persist Bearer credentials in `localStorage`, `sessionStorage`, IndexedDB, persisted Redux/Vue/Pinia state, service worker caches, or URLs and their query strings or fragments. The access token lives in page memory only.

Core keeps access and refresh tokens in page memory. For same-origin requests with a valid UUID v4 in `X-Platform-Browser-Tab`, Core also sets a refresh cookie scoped to `/api/auth/refresh`. This lets the tab resume its session after a reload. Core application routes require a bearer token. Ordinary token refresh uses the refresh token in the request body. See the [Core session contract](AUTHENTICATION_AUTHORIZATION.en.md#session-and-token-contract).

For `/api/control` the browser uses an opaque `HttpOnly`, `Secure`, `SameSite=Strict` cookie, same-origin requests and `X-Platform-Commercial-Session`. The server rejects a mismatch between the expected user and session. MFA and one-time workspace sign-in use distinct short-lived cookies. [Commercial](COMMERCIAL_SECURITY.en.md) checks operator assignments before issuing a scoped token and on each operator request. The single-use OAuth marker contains a non-secret client ID, state hash, provider, purpose and expiry. Web storage excludes tokens and authorization codes.

Serve the UI and API on the same origin, for example `https://platform.example.com/` with `/api/*`. The API does not reflect arbitrary origins or send `Access-Control-Allow-Origin: *`. Use an explicit allowlist for any future cross-origin deployment.

`ClientContext` remains an internal object and is not serialized entirely. The account owner sees only interface details for their sessions: session ID, session flag, browser, OS, device, IP, approximate location, and timestamps. The fingerprint hash, internal risk signals, trusted proxy status, original redirect headers, and data from another account are not exposed.

## Client context, trusted proxy, device, and GeoIP

Middleware builds an immutable `ClientContext` once per request. It includes the resolved IP, `User-Agent`, `Accept-Language`, locale, time zone and how it was selected, normalized client hints, device details, optional client instance ID and device HMAC, approximate GeoIP result and request ID. Handlers use this shared context.

The direct peer address is authoritative by default. Core considers `Forwarded` and `X-Forwarded-For` only when that peer matches an IP or CIDR in `TRUSTED_PROXIES`. It follows the chain toward the client up to the first untrusted address and ignores invalid values. JSON fields and untrusted forwarding headers cannot set the address used for security checks.

A local adapter identifies the browser, OS, device type or model and client type. Avoid invasive fingerprinting through canvas, audio, fonts, WebGL or hardware serial numbers. The client instance UUID and server session ID are separate. The device fingerprint uses HMAC-SHA-256 over a small set of stable normalized signals excluding IP, GeoIP, tokens and time zone. Store only the binary HMAC and use it as a risk signal. It cannot authenticate a user.

GeoIP estimates location using a local MaxMind GeoLite2 database. Private, reserved, local or invalid addresses, a missing database or a lookup error give an unknown location. No outbound HTTP lookup is required. Keep the binary database out of Git. Base Compose binds Redis to loopback. `compose.prod.yaml` requires `REDIS_PASSWORD`, passes it to Redis and removes the host port. Core reads the password from the environment, stores sessions in PostgreSQL and looks up GeoIP locally.

The deployment sets audit retention. IP, User-Agent, approximate location, client instance ID and device HMAC are security and personal data. Keep passwords, credential hashes, access and refresh tokens, TOTP secrets, recovery and verification codes, SMTP credentials and raw signatures out of audit metadata and general logs. GeoIP, time zone, forwarding headers and fingerprint changes alone do not prove compromise.
