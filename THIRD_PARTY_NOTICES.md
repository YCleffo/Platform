# Сторонние компоненты Platform

Русский · [English](THIRD_PARTY_NOTICES.en.md)

Здесь перечислены сторонние материалы, которые входят в сборку Platform или используются при её запуске. Каждый компонент распространяется на условиях своей лицензии.

## Шрифты, иконки и исходные материалы

| Компонент | Использование | Автор и лицензия |
| --- | --- | --- |
| [Inter](https://github.com/rsms/inter) | Локальный шрифт интерфейса | The Inter Project Authors, [SIL OFL 1.1](apps/frontend/public/licenses/Inter-OFL.txt) |
| [Roboto](https://github.com/googlefonts/roboto-classic) | Локальный шрифт интерфейса, обычное и курсивное начертания | The Roboto Project Authors, [SIL OFL 1.1](apps/frontend/public/licenses/Roboto-OFL.txt) для используемых файлов |
| [Space Mono](https://github.com/googlefonts/spacemono) | Локальный моноширинный шрифт | The Space Mono Project Authors, [SIL OFL 1.1](apps/frontend/public/licenses/SpaceMono-OFL.txt) |
| [Solar Linear](https://github.com/480-Design/Solar-Icon-Set) | Локальные иконки интерфейса, знак Platform и фавикон | 480 Design, Damir Tuarshe, [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Иконки сведены в спрайт и окрашиваются темой. |
| [QR Code Generator](https://www.nayuki.io/page/qr-code-generator-library) | Генерация QR-кодов в браузере | Project Nayuki, MIT. Локальная копия с уведомлением в [qrcodegen.ts](apps/frontend/src/shared/qr/qrcodegen.ts). |
| [Monkeytype Themes](https://github.com/monkeytypegame/monkeytype/tree/master/frontend/static/themes) | Источник названий и исходных цветов для части палитр. Остальные оттенки Platform рассчитывает из этих значений. | Monkeytype и авторы тем, [GPL-3.0](https://github.com/monkeytypegame/monkeytype/blob/master/LICENSE) у исходного проекта. |

## Библиотеки браузера

| Пакет | Лицензия |
| --- | --- |
| [Vue](https://github.com/vuejs/core), [Vue Router](https://github.com/vuejs/router), [Vue I18n](https://github.com/intlify/vue-i18n), [Pinia](https://github.com/vuejs/pinia) | MIT |
| [zip.js](https://github.com/gildas-lormeau/zip.js), [highlight.js](https://github.com/highlightjs/highlight.js) | BSD-3-Clause |
| [hash-wasm](https://github.com/Daninet/hash-wasm) | MIT |
| [PDF.js](https://github.com/mozilla/pdf.js) | Apache-2.0 |

Точные версии, включая транзитивные пакеты и инструменты разработки, содержатся в [package-lock.json фронтенда](apps/frontend/package-lock.json). Тексты лицензий поставляются в самих пакетах.

## Серверные библиотеки

- Core использует пакеты [Yii](https://github.com/yiisoft) (BSD-3-Clause), [AWS SDK](https://github.com/aws/aws-sdk-php) и [GeoIP2](https://github.com/maxmind/GeoIP2-php) (Apache-2.0), [Device Detector](https://github.com/matomo-org/device-detector) (LGPL-3.0-or-later), а также [Symfony](https://github.com/symfony), [Guzzle](https://github.com/guzzle/guzzle), [Predis](https://github.com/predis/predis), [Web Push](https://github.com/web-push-libs/web-push-php), [WebAuthn](https://github.com/web-auth/webauthn-lib), [HttpSoft HTTP Message](https://github.com/httpsoft/http-message) и [PSR](https://www.php-fig.org/psr/) (MIT). Полный перечень версий, лицензий и исходников пакетов в [composer.lock Core](apps/backend/composer.lock).
- Commercial использует [Symfony](https://github.com/symfony), [Doctrine](https://github.com/doctrine) и [Monolog](https://github.com/Seldaek/monolog) (MIT). Полный перечень версий, лицензий и исходников пакетов в [composer.lock Commercial](apps/control-plane/composer.lock).

## Среда выполнения и инструменты

- PHP, Composer, FrankenPHP, Caddy, PostgreSQL, Redis, SeaweedFS и Mailpit используются как отдельные среды выполнения и сервисы. Совместимые версии, образы и их digest зафиксированы в [файлах Compose](compose.yaml), [конфигурации продакшена](compose.prod.yaml), [Dockerfile Core](apps/backend/docker/Dockerfile) и [каталоге infra](infra/). У каждого образа собственные лицензии на ОС и вложенные компоненты.
- Windows-агент использует [Microsoft .NET](https://github.com/dotnet/runtime), [Windows Desktop](https://github.com/dotnet/wpf) и системные API Windows. Состав платформенных зависимостей задан в [проектах агента](apps/agent/).
- TypeScript, Vite, Vitest, ESLint, Playwright, axe-core, инструменты PHP и генераторы документации используются при сборке и проверках. Версии инструментов находятся в lock-файлах фронтенда и серверов и в [lock-файле инструментов документации](scripts/documentation/package-lock.json).
