# Protection of transport, browser boundary, and secrets

[Русский](SECURITY_HARDENING.md) · English

## Browser and TLS boundary

Platform does not encrypt JSON with additional self-defined protocol. The correct boundary looks like this:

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

HTTPS protects the content of requests from listening by Wi-Fi, untrusted intermediary without trusted certificate, provider, intermediate network, and external observer. It does not hide data from the browser or DevTools. Therefore, encryption of request and response messages via JavaScript, obfuscation of Base64, and own “protected” protocols over HTTPS are prohibited.

## Requirements for production transport

Target schema of production route:

```text
Internet
    ↓
HTTPS :443
    ↓
TLS reverse proxy / Caddy
    ↓
non-public caddy_public network shared with the proxy
    ↓
application :80
```

`compose.prod.yaml` A separate production deployment configuration CPU/RAM/pids defines the backend, workers, Realtime, control plane, and databases with `infra/proxy/Caddyfile.example` target reverse proxy: SPA, API, WebSocket, TLS, and secure headers. `infra/s3/Caddyfile.example` The object store is published only via HTTPS. Internal HTTP must not become a public entry point. External Caddy must redirect HTTP to HTTPS (keeping port 80 for redirection and ACME), obtain and automatically update the valid certificate, and allow only TLS 1.2/1.3.

At the production node, Caddy must add:

```http
Strict-Transport-Security: max-age=31536000; includeSubDomains
```

HSTS is not applied to localhost. Local development continues to work via `http://localhost:8080`.

SPA receives `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` with `camera=(self)` and `microphone=(self)` for recording voice and video messages, `X-Frame-Options: DENY`, `Cross-Origin-Opener-Policy: same-origin` and CSP with `default-src 'self'`, `script-src 'self'` (plus `wasm-unsafe-eval` for PDF.js), `object-src 'none'`, `frame-ancestors 'none'`, `base-uri 'self'` and explicit `img-src`/`media-src`/`connect-src` for the application and public S3 origin. `style-src 'unsafe-inline'` is retained only because Vue applies associated inline styles; inline scripts are not allowed. Caddy limits JSON request bodies to 6 MB, and the streaming upload endpoints have a separate limit `MAX_UPLOAD_SIZE` that checks the actual size in the application. Hashified files `/assets/*` are cached as immutable over a year, SPA document — `no-cache`.

## Verification of production configuration

For `APP_ENV=prod` backend, the startup is rejected if required secrets (`AUTH_TOTP_ENCRYPTION_KEY`, `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY`, `REDIS_PASSWORD`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`) are missing, `REALTIME_ALLOWED_ORIGINS`, `TRUSTED_PROXIES`, `AUTH_PUBLIC_BASE_URL` or `DB_PASSWORD` (or `DB_PASSWORD_FILE`) is not set, Web Push is enabled without a full VAPID key set, or `APP_DEBUG` is enabled. Values marked with `CHANGE_ME`, `REPLACE_ME`, `TODO`, and `EXAMPLE_ONLY` are considered unsafe. The error message only mentions the variable name and does not reveal its value.

## API Headers and Caching

Shared middleware adds `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `X-Frame-Options: DENY`, and a restrictive CSP. It adds `Cache-Control: no-store` and `Pragma: no-cache` for `/api/auth/*` and `/api/core/*`. Handlers must not duplicate the policy. JSON and form requests have a 5 MB body limit. Chunked requests without `Content-Length` are buffered only up to that limit. The streaming routes `PUT /api/storage/files`, `PUT /api/device-agent/storage/file`, and `POST /api/media/upload/*` enforce their own file limits without buffering the body.

`/health/live` does not contact dependencies. `/health/ready` checks the database schema, Redis, and the freshness of the heartbeat-enabled workers, but does not perform S3 requests. S3 availability is reflected via a separate `/health/storage`, so that the unavailable object storage is not reloaded the entire backend.

## Errors and Logging

Unprocessed error returns as a localized `http.internal_error` without an exception message, SQL, trace, paths, or environment values. The logger receives only the stable error code and exception type, but not the object `Throwable`, its message, arguments, or request body.

The request body is not logged by default. Never log `Authorization`, `Cookie`, `Set-Cookie`, passwords, raw access, refresh, activation, or reset tokens, SMTP or database credentials, security stamps, or the device fingerprint secret. If HTTP access logs are added, exclude or mask sensitive fields and keep only the request ID, method, route name, status, duration, permitted account ID, IP, User-Agent, and stable error code.

## Created materials

`tests/_output` — local temporary sensitive data. Codeception can store the response body in there when the test fails, including one-time tokens, but the directory is excluded from Git, Docker image, and project archive. Test sources, Codeception configuration, and test data remain part of the project.

## Contract of existing browser client

Do not persist Bearer credentials in `localStorage`, `sessionStorage`, IndexedDB, persisted Redux/Vue/Pinia state, service worker caches, or URLs and their query strings or fragments. The access token lives in page memory only.

The SPA keeps Core, Commercial customer and Commercial operator sessions separate. Core preserves its existing in-memory bearer token and HttpOnly refresh cookie. The Commercial customer cabinet uses a server session with an opaque identifier in an HttpOnly, Secure, SameSite=Strict cookie scoped to `/api/control`. Cabinet tokens are never returned in JSON or placed in web storage. Cookie authentication requires a same-origin request and the `X-Platform-Commercial-Session` header. The server resolves the authenticated user and rejects a request when the tab's expected user no longer matches the session. Commercial operator and API clients still use bearer tokens. The one-time OAuth marker contains only a non-secret client ID and state hash. [Core session contract](AUTHENTICATION_AUTHORIZATION.en.md#session-and-token-contract)

Preferred production topology — interface and API from one source (`https://platform.example.com/` and `/api/*`). The API does not expose arbitrary CORS sources, does not return `Access-Control-Allow-Origin: *`, and does not reflect any Origin header. Different sources in the future require a explicit allowed list; account data along with arbitrary sources are prohibited.

`ClientContext` remains an internal object and is not serialized entirely. The account owner sees only interface details for their sessions: session ID, session flag, browser, OS, device, IP, approximate location, and timestamps. The fingerprint hash, internal risk signals, trusted proxy status, original redirect headers, and data from another account are not exposed.

## Client context, trusted proxy, device, and GeoIP

One immutable `ClientContext` is calculated by the intermediate processor once and contains a specific IP, `User-Agent`, `Accept-Language`, language, time zone, and source of its definition, client normalization hints, device details, optional client instance ID, optional device signature HMAC, approximate GeoIP, and request ID. The request processors do not interpret headers independently.

The direct connection address is defaulty authoritative. `Forwarded` and `X-Forwarded-For` are only considered when the direct connection node matches a explicit IP or CIDR in `TRUSTED_PROXIES`. The chain starts from the application to the client and stops at the first untrusted address; incorrect values are ignored. Neither the JSON request nor the untrusted proxy header sets an IP for security checks.

The definition of the device is local, through an adapter: browser, OS, general device type/model, and client type. Collection via canvas, audio, fonts, WebGL, or hardware serial number and other invasive methods of capturing a snapshot are prohibited. The UUID of the client instance is not equal to the server session ID. The device snapshot is HMAC-SHA-256 based on a small set of stable normalized signals without IP, GeoIP, tokens, and time zone; it is stored only as binary HMAC and used as a risk signal, not for identity or authentication proof.

GeoIP — approximate location based on IP. Private, reserved, local, incorrect addresses and absence of database result in unknown location. The adapter reads the local MaxMind GeoLite2 database according to configuration; the binary database is not committed. Absence of database or search error does not break the request, no external HTTP call is required. Redis is not a source of truth for sessions or GeoIP. In production, Redis is running with `REDIS_PASSWORD`; the runtime client sends the password from the environment, and the absence of a password is rejected by the production configuration check. Redis is published only in non-public Docker network and on loopback, without internet access.

Audit storage period — installation policy. IP, User-Agent, approximate location, client instance ID, and device HMAC signature are security and personal data. Passwords, hashes, session/token updates, TOTP secrets, backup codes, verification secrets, SMTP credentials, and original signatures do not belong to audit metadata or arbitrary logs. GeoIP, time zone, redirect headers, and signature signals are not evidence of compromise.
