# Platform third-party notices

[Русский](THIRD_PARTY_NOTICES.md) · English

This file lists third-party materials bundled with Platform or used to run it. Each component is distributed under its own license.

## Fonts, icons, and source material

| Component | Use | Author and license |
| --- | --- | --- |
| [Inter](https://github.com/rsms/inter) | Locally bundled interface font | The Inter Project Authors, [SIL OFL 1.1](apps/frontend/public/licenses/Inter-OFL.txt) |
| [Roboto](https://github.com/googlefonts/roboto-classic) | Locally bundled interface font, regular and italic | The Roboto Project Authors, [SIL OFL 1.1](apps/frontend/public/licenses/Roboto-OFL.txt) for the bundled files |
| [Space Mono](https://github.com/googlefonts/spacemono) | Locally bundled monospace font | The Space Mono Project Authors, [SIL OFL 1.1](apps/frontend/public/licenses/SpaceMono-OFL.txt) |
| [Solar Linear](https://github.com/480-Design/Solar-Icon-Set) | Local interface icons, Platform mark, and favicon | 480 Design, Damir Tuarshe, [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). The icons are combined into a sprite and recolored by the theme. |
| [QR Code Generator](https://www.nayuki.io/page/qr-code-generator-library) | In-browser QR code generation | Project Nayuki, MIT. The local copy and its notice are in [qrcodegen.ts](apps/frontend/src/shared/qr/qrcodegen.ts). |
| [Monkeytype Themes](https://github.com/monkeytypegame/monkeytype/tree/master/frontend/static/themes) | Names and base colors for some palettes. Platform derives the other shades from those values. | Monkeytype and theme authors, [GPL-3.0](https://github.com/monkeytypegame/monkeytype/blob/master/LICENSE) for the upstream project. |

## Browser libraries

| Package | License |
| --- | --- |
| [Vue](https://github.com/vuejs/core), [Vue Router](https://github.com/vuejs/router), [Vue I18n](https://github.com/intlify/vue-i18n), [Pinia](https://github.com/vuejs/pinia) | MIT |
| [zip.js](https://github.com/gildas-lormeau/zip.js), [highlight.js](https://github.com/highlightjs/highlight.js) | BSD-3-Clause |
| [hash-wasm](https://github.com/Daninet/hash-wasm) | MIT |
| [PDF.js](https://github.com/mozilla/pdf.js) | Apache-2.0 |

The [frontend package-lock.json](apps/frontend/package-lock.json) records the exact versions, including transitive dependencies and development tools. The packages carry their respective license texts.

## Server libraries

- Core uses [Yii](https://github.com/yiisoft) (BSD-3-Clause), [AWS SDK](https://github.com/aws/aws-sdk-php) and [GeoIP2](https://github.com/maxmind/GeoIP2-php) (Apache-2.0), [Device Detector](https://github.com/matomo-org/device-detector) (LGPL-3.0-or-later), and [Symfony](https://github.com/symfony), [Guzzle](https://github.com/guzzle/guzzle), [Predis](https://github.com/predis/predis), [Web Push](https://github.com/web-push-libs/web-push-php), [WebAuthn](https://github.com/web-auth/webauthn-lib), [HttpSoft HTTP Message](https://github.com/httpsoft/http-message), and [PSR](https://www.php-fig.org/psr/) (MIT). See [Core composer.lock](apps/backend/composer.lock) for the full list of versions, licenses, and source repositories.
- Commercial uses [Symfony](https://github.com/symfony), [Doctrine](https://github.com/doctrine), and [Monolog](https://github.com/Seldaek/monolog) (MIT). See [Commercial composer.lock](apps/control-plane/composer.lock) for the full list of versions, licenses, and source repositories.

## Runtime and tools

- PHP, Composer, FrankenPHP, Caddy, PostgreSQL, Redis, SeaweedFS, and Mailpit run as separate runtimes or services. Compatible versions, images, and digests are recorded in [Compose](compose.yaml), [production configuration](compose.prod.yaml), the [Core Dockerfile](apps/backend/docker/Dockerfile), and [infra](infra/). Each image has its own operating-system and bundled component licenses.
- The Windows Agent uses [Microsoft .NET](https://github.com/dotnet/runtime), [Windows Desktop](https://github.com/dotnet/wpf), and Windows system APIs. Platform dependencies are declared in the [Agent projects](apps/agent/).
- TypeScript, Vite, Vitest, ESLint, Playwright, axe-core, PHP tools, and documentation generators are used for builds and checks. Versions are in the frontend and backend lockfiles and the [documentation tools lockfile](scripts/documentation/package-lock.json).
