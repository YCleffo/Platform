# Interface, API and email language

[Русский](INTERNATIONALIZATION.md) · English

## Vue interface

On startup, `apps/frontend/src/shared/i18n/index.ts` selects the language in the following order.

1. An explicit `platform.locale` setting in browser `localStorage`. Values `ru` and `en` pin the language. The value `system` follows the device language.
2. With no stored key, the Core account language takes effect after sign-in. If the account has no preference, the current Education context can provide a locale.
3. The first supported language from `navigator.language` and `navigator.languages`. The interface defaults to English if neither source provides a supported language.

The interface switch updates the browser preference. Selecting the current device language stores `system`. Changes from another tab or the device update the interface and the document's `lang` attribute. If local storage is unavailable, the selection lasts for the current page. Signing out clears session preferences and keeps the browser setting.

Saving the **account** language and time zone is a separate operation via `PATCH /api/auth/me/preferences`. The `locale` in `GET /api/auth/me` represents the account preference. The language of a specific response appears in `Content-Language` and can differ. See [user settings](USER_SETTINGS_PRIVACY.en.md).

The Core and Commercial clients send the active language in `Accept-Language`. When the browser preference is explicit, including `system`, the Core client also sends `X-Client-Locale`. Without an explicit selection the header is absent, allowing the saved account language to take effect on session restoration. Changing language refreshes an open search and discards late results in the previous language.

## Core request locale

`LocaleResolver` considers these sources in order. URL parameters and GeoIP play no part in language selection.

| Priority | Source |
| --- | --- |
| 1 | Explicit `X-Client-Locale` |
| 2 | `core.accounts.locale` on an authenticated request |
| 3 | `Accept-Language` by weight, preserving source order for ties |
| 4 | `APP_DEFAULT_LOCALE`, which defaults to `ru-RU` |

`LocaleNormalizer` and `SupportedLocales` map `ru`, `ru_RU`, `ru-KZ` and other Russian variants to `ru-RU` and English variants to `en-US`. Another valid tag such as `de-DE` selects English. Empty or malformed values are skipped. In `Accept-Language`, a range with `q=0` or an invalid weight is skipped and `*` selects the configured default.

The session records its initial locale in `auth_sessions.client_locale`. Core builds an immutable `ClientContext` for each request and refines it after authentication. Modules use this context without mutating the translator's global locale. Core runs independently of Education.

## Core responses

`ResponseFactory` sets `Content-Language` and adds `Accept-Language` and `X-Client-Locale` to `Vary`, preserving existing entries. Routes under `/api/auth/*` and `/api/core/*` also use `Cache-Control: no-store`.

```json
{
  "error": {
    "code": "auth.invalid_credentials",
    "message": "The username or password is invalid.",
    "requestId": "..."
  }
}
```

Errors require `code` and `message`. The factory includes `requestId` when a request context is available and `fields` and `meta` when supplied. For `validation.failed`, the HTTP 422 response groups lists of `{code, message}` by field path. Unknown users and incorrect passwords produce the same error.

The API boundary maps domain errors to statuses and message identifiers. Normalization covers framework errors and statuses 400, 401, 403, 404, 405, 409, 413, 415, 422, 429, 500 and 503. An unhandled exception produces `http.internal_error`. Responses exclude `Throwable::getMessage()`, exception classes, traces, SQL, paths and secrets.

## Catalogs and formatting

- Core catalogs live in `apps/backend/resources/messages/ru-RU/app.php` and `apps/backend/resources/messages/en-US/app.php`. Use ICU parameters and `IntlMessageFormatter` for dynamic values. Keep identifiers such as `http.*`, `validation.*`, `auth.*`, `account.*`, `person.*`, `rbac.*` and `session.*` stable across translations.
- Development and test environments expose an unresolved identifier. In production `TranslationService` substitutes a localized `http.internal_error`. If that key is also unavailable, it returns `An error occurred.`.
- Shared Vue labels, placeholders, errors and accessible names live in `apps/frontend/src/shared/i18n/messages/ru.ts` and `apps/frontend/src/shared/i18n/messages/en.ts`. Education, Activity, Mafia, Chat and Notifications own additional dictionaries. The shared shell and notifications work without loading Education dictionaries.
- Use `apps/frontend/src/shared/formatting/` for dates, times, durations, sizes, currency and numbers. Respect the account time zone. Billing notifications use the UTC calendar date for the billing period.
- Names, authored text, file metadata, UUIDs, timestamps, enum values, permission codes and pagination parameters retain their original values. The interface translates system labels and formats the presentation of data.

System labels in the [Workspace](WORKSPACE_ARCHITECTURE.en.md) dashboard, search and trash, default catalog descriptions and [Activity](ACTIVITY_ENGINE_V3.en.md) result messages use the request locale. Stored values remain intact.

On the first [personal sign-in](AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in), Core names the organization “Personal workspace” or “Личное пространство” using the request locale. Switching languages keeps the existing organization name.

The `language` setting in Typing and Logic selects the language of the exercise content. Switching the interface language preserves the exercise in an ongoing attempt. Typing uses the English keyboard layout in programming modes.

## Core email and notifications

Communication uses separate `<code>.subject.txt`, `<code>.html` and `<code>.txt` files in each `apps/backend/resources/email/<locale>/` directory. API translations and email templates have separate roles.

| Scenario | Language selection |
| --- | --- |
| Interactive activation, password reset and change, external identity, MFA and security | Request language from `ClientContext` |
| Background event or product email | Recipient account language, then `APP_DEFAULT_LOCALE` |
| Administrator inviting a user | Invited account language, then `APP_DEFAULT_LOCALE` |

`EmailService` records the resulting tag in the outbox event. A subsequent change of preference does not affect delivery or retries of that message.

For [Web Push](NOTIFICATIONS.en.md#web-push), the server formats system labels in `title` and `full` mode using the account language at delivery. When the body is absent, including in `generic` and `title` mode, the service worker uses the first supported language in `navigator.language` and `navigator.languages`. It defaults to English. A language selected in an open tab has no effect on this message.

## Commercial and Windows

For responses with `error.message`, Commercial selects `ru` or `en` using the weights in `Accept-Language`. If neither is acceptable, it defaults to English. `ApiErrorResponse` selects a public message from the error catalog, sets `Content-Language` and adds `Accept-Language` to `Vary`. Clients map `error.code` to their own translations. Changing the language preserves the code and HTTP status. M2M errors follow the same rules. Successful service payloads, signed documents and machine codes are language-independent.

Commercial selects email language independently of Core. Registration, verification resend and password reset requests give precedence to an explicit `locale` field. Otherwise `ApiRequest::locale` chooses the first supported language with positive weight from `Accept-Language` in preference order. Invitations, password changes, MFA, recovery codes and passkey changes use the same header. An invitation uses the sender's request language.

`ControlLocale` accepts Russian and English tags with optional script and region. Events store `ru` or `en`. An unsupported explicit value or no suitable language produces `en`. The operator refund review email contains both languages. See [email previews](../operations/EMAIL_PREVIEW.en.md).

The [Windows agent](../../apps/agent/README.en.md) and Credential Provider use the Windows interface language. Russian language variants select Russian. Other languages select English. Protocol codes remain stable.

## Checks

Run `npm run check:i18n` from `apps/frontend`. It checks keys, parameters, module dictionaries, system notifications and text in templates. The application and service worker share [device language selection and notification copy](../../apps/frontend/src/shared/i18n/device.ts). After editing that file, run `npm run check:i18n -- --write-worker` to update the embedded code. The regular check reports drift without writing files.

For Core run `tests/Unit/Core/Internationalization`, `tests/Unit/Notifications` and `InternationalizationCest` in an isolated environment. Commercial checks request language and email content in `ControlLocaleTest`, `HttpErrorResponsesTest`, `SecurityEmailContextTest` and `OutboxEmailTest`. Store text in UTF-8.
