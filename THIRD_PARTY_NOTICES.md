# Сторонние компоненты Platform

Русский · [English](THIRD_PARTY_NOTICES.en.md)

Здесь перечислены сторонние материалы, которые входят в сборку Platform или используются при её запуске. Каждый компонент распространяется на условиях своей лицензии.

## Условия поставки

В корне репозитория нет единой лицензии на Platform. В [манифесте Core](apps/backend/composer.json) указаны [шаблон Yii API](https://github.com/yiisoft/app-api) и BSD-3-Clause. [Исходное уведомление](apps/backend/YII-LICENSE.txt) входит в образ Core. В [манифесте Commercial](apps/control-plane/composer.json) указано `proprietary`. [Фронтенд](apps/frontend/package.json) и [инструменты документации](scripts/documentation/package.json) отмечены в npm как частные проекты. Эти записи не определяют условия распространения всего продукта. Перед передачей сборки уточните их у правообладателя. [Подписки и права установок](docs/architecture/COMMERCIAL_CONTROL_PLANE.md#лицензирование-и-релизы) регулируют доступ к функциям внутри приложения.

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
| [PDF.js](https://github.com/mozilla/pdf.js) | Apache-2.0 для библиотеки. У сопутствующих файлов отдельные условия, приведённые ниже. |
| [LiveKit JS](https://github.com/livekit/client-sdk-js) (`livekit-client`) | Apache-2.0 |

[package-lock.json](apps/frontend/package-lock.json) фиксирует дерево зависимостей, включая опциональные пакеты и инструменты разработки. [Сборка Vite](apps/frontend/vite.config.ts) записывает в `dist/licenses/dependencies.json` имена, версии, обозначения и тексты лицензий пакетов, попавших в сборку. Сюда входят и модули, загружаемые по требованию, например звонки и просмотр документов. При отсутствии обозначения или текста лицензии сборка останавливается.

[Предпросмотр PDF](apps/frontend/src/shared/media/pdfPreview.ts) также использует [таблицы символов Adobe](https://github.com/mozilla/pdfjs-dist/blob/master/cmaps/LICENSE), шрифты Foxit и [Liberation Sans](https://github.com/mozilla/pdfjs-dist/blob/master/standard_fonts/LICENSE_LIBERATION), декодеры JBIG2 и OpenJPEG. В `dist/licenses/pdfjs-dist.txt` собираются оригинальные уведомления из `cmaps`, `standard_fonts` и `wasm` установленного `pdfjs-dist`, включая сопутствующие уведомления об опциональных декодерах. Для версии 1.07.4 шрифта Liberation Sans в этом пакете приложен GPL v2 с исключениями. Это отдельный набор шрифтов просмотра PDF. Для палитр Monkeytype приложен [текст GPL v3 исходного проекта](apps/frontend/public/licenses/Monkeytype-GPL-3.0.txt).

Два архива поставляются без текста лицензии. Для [Vue Devtools API 6.6.4](apps/frontend/licenses/vue-devtools-api-6.6.4.txt) используется [оригинал MIT](https://github.com/vuejs/devtools-v6/blob/df6ab6bb7791a7a525a97990de73b3ea5e9a1941/LICENSE). Для [Buf Protobuf 1.10.1](apps/frontend/licenses/bufbuild-protobuf-1.10.1.txt) объединены [текст Apache-2.0](https://github.com/bufbuild/protobuf-es/blob/v1.10.1/LICENSE) и [уведомление Google BSD](https://github.com/bufbuild/protobuf-es/blob/v1.10.1/packages/protobuf/src/google/varint.ts). При обновлении пакетов сверьте оригиналы. Вместе с сайтом поставляйте [уведомления](apps/frontend/public/third-party-notices.txt) и весь каталог `licenses/`.

## Серверные библиотеки

- Core использует пакеты [Yii](https://github.com/yiisoft) (BSD-3-Clause), [AWS SDK](https://github.com/aws/aws-sdk-php) и [GeoIP2](https://github.com/maxmind/GeoIP2-php) (Apache-2.0), [Device Detector](https://github.com/matomo-org/device-detector) (LGPL-3.0-or-later), а также [Symfony](https://github.com/symfony), [Guzzle](https://github.com/guzzle/guzzle), [Predis](https://github.com/predis/predis), [Web Push](https://github.com/web-push-libs/web-push-php), [WebAuthn](https://github.com/web-auth/webauthn-lib), [HttpSoft HTTP Message](https://github.com/httpsoft/http-message) и [PSR](https://www.php-fig.org/psr/) (MIT). Полный перечень версий, лицензий и исходников пакетов в [composer.lock Core](apps/backend/composer.lock).
- Commercial использует [Symfony](https://github.com/symfony), [Doctrine](https://github.com/doctrine), [Monolog](https://github.com/Seldaek/monolog) и [WebAuthn](https://github.com/web-auth/webauthn-lib) (MIT). Полный перечень версий, лицензий и исходников пакетов в [composer.lock Commercial](apps/control-plane/composer.lock).

## Среда выполнения и инструменты

Состав сервисов и инструментов определяют [Compose](compose.yaml), [настройки промышленной среды](compose.prod.yaml) и Dockerfile [Core](apps/backend/docker/Dockerfile) и [Commercial](apps/control-plane/docker/Dockerfile). При выпуске сохраняйте лицензии в `vendor/` и уведомления о пакетах внутри поставляемых образов. По тегу образа нельзя определить все пакеты ОС и параметры компиляции.

| Компонент | Назначение и условия разработчиков |
| --- | --- |
| [PHP 8.3](https://www.php.net/license/3_01.txt), [FrankenPHP 1.14.2](https://github.com/php/frankenphp/blob/v1.14.2/LICENSE), [Caddy 2.11.9](https://github.com/caddyserver/caddy/blob/v2.11.9/LICENSE), [Composer](https://github.com/composer/composer) | PHP License 3.01, MIT, Apache-2.0 и MIT соответственно. Composer устанавливает зависимости. |
| [PostgreSQL](https://www.postgresql.org/about/licence/), [gosu 1.20](https://github.com/tianon/gosu/blob/29b939aa5bd4dc588af765b8248f6e39150d2565/LICENSE), [jq](https://github.com/jqlang/jq/blob/master/COPYING) | Базы данных, запуск контейнера и [резервное копирование](infra/backup/Dockerfile). В [образе PostgreSQL](infra/postgres/Dockerfile) каталог `/usr/local/share/licenses/gosu/` содержит лицензию gosu (Apache-2.0), уведомления [Go](https://go.dev/LICENSE), [moby/sys/user](https://github.com/moby/sys/blob/user/v0.4.1/LICENSE) и [x/sys](https://github.com/golang/sys/blob/v0.1.0/LICENSE), а также `go.mod` и `go.sum`. |
| [Redis 8](https://redis.io/legal/licenses/) | Временное состояние. Для этой серии Redis предлагает выбор между RSALv2, SSPLv1 и AGPLv3. |
| [SeaweedFS](https://github.com/seaweedfs/seaweedfs/blob/master/LICENSE), [Mailpit](https://github.com/axllent/mailpit/blob/develop/LICENSE) | Опциональное [S3-хранилище](compose.s3.yaml) (Apache-2.0) и локальный приём почты (MIT) |
| [FFmpeg и ffprobe](https://ffmpeg.org/legal.html) | В Core пакет `ffmpeg` из Debian 13 собран с `--enable-gpl`. Утилиты указывают GPL-2.0-or-later в `ffmpeg -L` и `ffprobe -L`. Уведомления пакета находятся в `/usr/share/doc/ffmpeg/copyright`, текст GPL v2 — в `/usr/share/common-licenses/GPL-2`. При обновлении образа сверьте параметры через `ffmpeg -buildconf`. |
| [LiveKit Server](https://github.com/livekit/livekit), [coturn](https://github.com/coturn/coturn/blob/master/LICENSE) | Опциональный сервер звонков (Apache-2.0) и ретранслятор TURN (BSD-3-Clause) |
| [Prometheus](https://github.com/prometheus/prometheus), [Alertmanager](https://github.com/prometheus/alertmanager), [Grafana](https://grafana.com/licensing/), экспортёры [PostgreSQL](https://github.com/prometheus-community/postgres_exporter), [Redis](https://github.com/oliver006/redis_exporter) и [node](https://github.com/prometheus/node_exporter), [Python](https://docs.python.org/3/license.html) | [Опциональный мониторинг](compose.observability.yaml). Grafana OSS распространяется под AGPLv3. На Python работает локальный [приёмник уведомлений](infra/observability/alert-sink/server.py). |
| [Docker CLI](https://github.com/docker/cli), [libfaketime](https://github.com/wolfcw/libfaketime) | [Обработчик развёртывания](infra/provisioner/Dockerfile.worker) и [изолированные проверки времени в биллинге](compose.billing-clock.yaml) соответственно |
| [.NET 10](https://github.com/dotnet/runtime), [Windows Forms](https://github.com/dotnet/winforms), API Windows | [Настольный агент](apps/agent/Agent/Platform.Agent.csproj), [служба](apps/agent/Service/Platform.Service.csproj) и [локальный HTTPS-прокси](scripts/vmware/HostHttpsProxy/HostHttpsProxy.csproj) |

### Модули сервера и проверка поставки

В промышленные образы Core и Commercial входит [общий файл уведомлений FrankenPHP](infra/licenses/frankenphp.txt) по пути `/usr/local/share/licenses/frankenphp.txt`. Он содержит версии, ссылки на исходники и тексты из модулей, перечисленных командой `frankenphp build-info`. В их числе [Mercure 1.1.9](https://github.com/dunglas/mercure/tree/v1.1.9) и [его модуль Caddy](https://github.com/dunglas/mercure/tree/v1.1.9/caddy) с [AGPL-3.0 и исключением Mercure Library Exception](https://mercure.rocks/docs/hub/license), а также [Vulcain 1.4.6](https://github.com/dunglas/vulcain/blob/v1.4.6/COPYRIGHT) с [AGPL-3.0](https://github.com/dunglas/vulcain/blob/v1.4.6/LICENSE). Эти модули скомпилированы в сервер. Список активных обработчиков определяется конфигурацией Caddy. Лицензия PHP и уведомления встроенных расширений доступны в `/usr/src/php.tar.xz`, уведомления пакетов Debian — в `/usr/share/doc/`.

Compose подключает каталог `infra/licenses` к сборкам автоматически. Для прямой сборки из корня передайте `--build-context server-notices=infra/licenses` для целей `prod` Core и `app` или `dev` Commercial. При смене версии сервера [обновите и проверьте уведомления](scripts/documentation/README.md#уведомления-сервера). CI проверяет состав сервера, файл в образе и наличие обозначения и текста лицензии каждого установленного пакета Composer.

### Инструменты и внешние сервисы

TypeScript, Vite, Vitest, ESLint, Playwright, axe-core, инструменты PHP, DBML, Mermaid и Pyright нужны для сборки и проверок. См. [lock-файл документации](scripts/documentation/package-lock.json) и lock-файлы приложений. Зависимость документации `khroma@2.1.0` поставляет [лицензию MIT](https://github.com/fabiospampinato/khroma/blob/master/license) отдельно от метаданных пакета.

[Опциональные адаптеры аналитики](apps/frontend/public/metrics-frame.js) загружают внешний код провайдера по [правилам статистики Commercial](docs/architecture/COMMERCIAL_CONTROL_PLANE.md#публикации-и-статистика-сайта). У провайдеров платежей, SMTP и внешнего входа, а также у подключаемых оператором баз GeoIP действуют свои условия использования сервисов и данных.
