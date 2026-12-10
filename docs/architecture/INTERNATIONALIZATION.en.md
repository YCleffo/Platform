# Core internationalization and API localization

[Русский](INTERNATIONALIZATION.md) · English

## Responsibility area and dependency direction

Core localization — a single execution environment for API localization and system messages. It is responsible for normalizing locales, supporting supported locales, defining local requests, maintaining the unchanging locale context, translation, response headers, and basic message catalogs. Communication uses the same localization foundation, but stores email templates in separate resources.

Non-optional and domain modules can define their own message identifiers or catalog categories, but use the common localization environment Core. It should not depend on non-optional modules. Education, Storage, Devices, Chat, and Games should not create their own localization determination methods or change the global localization translator.

## Localization contract

Supported localization values are BCP 47 canonical tags defined through `SupportedLocales`. The current setup supports `ru-RU` and `en-US`. Obsolete versions `ru`, `ru_RU`, `en`, and `en_US` are normalized by the existing `LocaleNormalizer`; arbitrary localization strings are not considered trusted.

Localization is determined separately for each request. The interface passes the explicitly selected language via a single header `X-Client-Locale`; query string parameters are not used for this purpose.

1. Anonymous request: `X-Client-Locale`, then `Accept-Language`, then `APP_DEFAULT_LOCALE`.
2. Authenticated request: `X-Client-Locale`, saved user settings `accounts.locale`, then `Accept-Language`, then `APP_DEFAULT_LOCALE`.

Manual selection is saved via `PATCH /api/auth/me/preferences`. Therefore, the overall browser settings do not override previously saved account choices. The actual locale is recorded in `auth_sessions.client_locale` when creating a session; the new `ClientContext` remains authoritative for subsequent requests.

Current family language policy:

```text
ru, ru-RU, ru-KZ, ru-BY -> ru-RU
any other supported language signal -> en-US
no usable language signal -> APP_DEFAULT_LOCALE (ru-RU)
```

Thus, `de-DE` or `fr-FR` is a foreign language signal and receives English, not the default value. GeoIP does not participate in language selection and can only be used for time zone and risk context.

`Accept-Language` weight values, original order, language, mask, incorrect values, and `q=0` are centrally processed by `LocaleResolver`. After authentication, the immutable `ClientContext` request is replaced by a new context considering the account locale; the global translator never changes globally.

## HTTP representation contract

Each localized API response contains a canonical locale:

```http
Content-Language: ru-RU
Vary: Accept-Language, X-Client-Locale
```

Existing `Vary` values are preserved, and both language headers are added once. The API for sensitive data uses `Cache-Control: no-store` simultaneously, so responses from different user contexts do not enter the global cache. Machine-readable data does not depend on locale: status codes and messages, UUIDs, enumeration values, permission codes, timestamps, pagination metadata, and user content are not translated.

Errors have a uniform structure:

```json
{
  "error": {
    "code": "auth.invalid_credentials",
    "message": "Неверное имя пользователя или пароль.",
    "requestId": "..."
  }
}
```

Inside `error` may exist `details`, `fields`, and `meta`. `validation.failed` is used for validation; errors in fields are grouped as `{code, message}`. The JSON code and structure do not depend on language, only the human-readable text changes.

HTTP headers provide mappings to the catalog for codes 400, 401, 403, 404, 405, 409, 413, 415, 422, 429, 500, and 503. Framework responses, such as for incorrect JSON or prohibited methods, are normalized there too. Unprocessed exceptions are logged only with secure code and class name, without `Throwable` object and its message; the client receives only localized `http.internal_error`; exception classes, trace, SQL, paths, secrets, tokens, and internal messages do not appear in the response.

## Catalogs and message identifiers

Basic catalogs are PHP arrays by the following paths:

```text
resources/messages/en-US/app.php
resources/messages/ru-RU/app.php
```

Message identifiers are semantic and stable (`http.*`, `validation.*`, `auth.*`, `account.*`, `person.*`, `rbac.*`, `session.*`). One identifier must exist in both directories and match a non-empty UTF-8 string. For numbers and dynamic values, ICU parameters are used via `IntlMessageFormatter`; localized sentences are not concatenated.

In development and testing, missing translations are explicitly marked with their identifier, and directory compliance tests fail with an error. In production environment, `TranslationService` replaces the missing public translation with a safe localized message `http.internal_error`.

## Domain boundary and user content boundary

Domain/application exceptions describe semantic errors and are independent of HTTP and locale. Request handlers map exception types to semantic message and status codes; they never display `Throwable::getMessage()` to the client. Only the response factory converts the message identifier into a public text.

Only system text and interface text is translated. User names, marks, contact details, arbitrary text, metadata of uploaded files, DB content, enum values, role/permission codes, and machine fields are passed unchanged.

## Integration with authentication

Authentication and authorization use the same response factory and request context localization. For unknown users and incorrect passwords, identical code `auth.invalid_credentials` and text are always returned, preventing account enumeration. Session errors, token updates, activation, password reset, permission issues, frequency limit restrictions, and service availability issues are specified by directory identifiers, not by string codes in the code.

## Integration with email

Communication receives canonical values of localization from the Core localization environment and forms emails from `resources/email/<locale>/...`. Topics, HTML, and regular email text are separated from API catalogs, but use the same normalization, supported locales, and language family policies. API translations are not used as email templates.

The transaction email language is determined by the source context:

```text
Interactive request → locale resolved for the current ClientContext
Background or system event → stored accounts.locale → APP_DEFAULT_LOCALE
Administrator invitation → invited account locale → APP_DEFAULT_LOCALE
```

The initiator administrator locale does not become the invited person's locale. Reset and password change emails, self-activation, external account, MFA, and security settings from active HTTP interaction use the interaction's locale. `EmailService` writes the final `ru-RU` or `en-US` directly into the Communication queue. The handler does not read `accounts.locale` again: changing the preference after creating an event does not change the language of an already sent email.

For each production template, `subject.txt`, `html`, and `txt` are required simultaneously in `ru-RU` and `en-US`. The application does not hide the absence of a mandatory translation by using a silent substitution with another language.

## Automatic checks

Tests cover required locales, catalog structure, UTF-8 strings, matching ru-RU/en-US keys, exactly three matching files per email template, and every `ApiMessage` constant. Regressions cover language families, `Accept-Language` weights, explicit locale headers, the stored preference, password-reset email language, the worker default, and event locale stability. Architecture checks reject obsolete `fail()` and `error_message` responses, raw exception text, string validator messages, and hardcoded errors at the API/HTTP boundary. Independent checks cover responses, exceptions, locales, parameter formatting, headers, and HTTP behavior for ru/en.

## Interface Vue

General texts are located in `apps/frontend/src/shared/i18n/messages/ru.ts` and `en.ts`. Education, Activity, and Chat contain dictionaries for their modules. Add labels, placeholders, messages, and available element names in both languages immediately. Store Cyrillic text in UTF-8 normal text. Use the selected locale for formatting dates and numbers.

`apps/frontend` from the catalog `npm run check:i18n` to verify dictionaries and source code encoding.
