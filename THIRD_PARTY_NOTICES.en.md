# Platform third-party notices

[Русский](THIRD_PARTY_NOTICES.md) · English

This file lists third-party materials bundled with Platform or used to run it. Each component is distributed under its own license.

## Scope

There is no repository-wide license file for Platform. The [Core manifest](apps/backend/composer.json) identifies the [Yii API project template](https://github.com/yiisoft/app-api) as BSD-3-Clause. The [original notice](apps/backend/YII-LICENSE.txt) ships in the Core image. The [Commercial manifest](apps/control-plane/composer.json) declares `proprietary`. The [frontend](apps/frontend/package.json) and [documentation tools](scripts/documentation/package.json) are private npm projects. These declarations do not establish distribution terms for the entire product. Obtain those terms from the rights holder before redistribution. The [subscription and deployment model](docs/architecture/COMMERCIAL_CONTROL_PLANE.en.md#licensing-and-releases) governs feature access inside the application.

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
| [PDF.js](https://github.com/mozilla/pdf.js) | Apache-2.0 for the library. See below for separate asset notices. |
| [LiveKit JS](https://github.com/livekit/client-sdk-js) (`livekit-client`) | Apache-2.0 |

[package-lock.json](apps/frontend/package-lock.json) records the dependency tree, including optional and development packages. The [Vite build](apps/frontend/vite.config.ts) emits `dist/licenses/dependencies.json` with package names, versions, license identifiers and texts for the code included in the bundle. This covers lazy imports such as calls and document previews. The build stops if a bundled package lacks a license identifier or text.

The [PDF preview](apps/frontend/src/shared/media/pdfPreview.ts) also uses [Adobe character maps](https://github.com/mozilla/pdfjs-dist/blob/master/cmaps/LICENSE), Foxit and [Liberation Sans](https://github.com/mozilla/pdfjs-dist/blob/master/standard_fonts/LICENSE_LIBERATION) fonts, and JBIG2 and OpenJPEG decoders. The build collects original notices from the installed `pdfjs-dist` package's `cmaps`, `standard_fonts` and `wasm` directories in `dist/licenses/pdfjs-dist.txt`, including notices for optional decoders. The package supplies GPL v2 with exceptions for Liberation Sans 1.07.4. These fonts are specific to PDF preview. The [upstream GPL v3 text](apps/frontend/public/licenses/Monkeytype-GPL-3.0.txt) accompanies the Monkeytype palettes.

Two archives omit the text. [Vue Devtools API 6.6.4](apps/frontend/licenses/vue-devtools-api-6.6.4.txt) uses the [upstream MIT file](https://github.com/vuejs/devtools-v6/blob/df6ab6bb7791a7a525a97990de73b3ea5e9a1941/LICENSE). [Buf Protobuf 1.10.1](apps/frontend/licenses/bufbuild-protobuf-1.10.1.txt) combines the [Apache-2.0 text](https://github.com/bufbuild/protobuf-es/blob/v1.10.1/LICENSE) and the [Google BSD notice](https://github.com/bufbuild/protobuf-es/blob/v1.10.1/packages/protobuf/src/google/varint.ts). Recheck the originals on upgrade. Keep the [public notices](apps/frontend/public/third-party-notices.txt) and the entire `licenses/` directory with the site.

## Server libraries

- Core uses [Yii](https://github.com/yiisoft) (BSD-3-Clause), [AWS SDK](https://github.com/aws/aws-sdk-php) and [GeoIP2](https://github.com/maxmind/GeoIP2-php) (Apache-2.0), [Device Detector](https://github.com/matomo-org/device-detector) (LGPL-3.0-or-later), and [Symfony](https://github.com/symfony), [Guzzle](https://github.com/guzzle/guzzle), [Predis](https://github.com/predis/predis), [Web Push](https://github.com/web-push-libs/web-push-php), [WebAuthn](https://github.com/web-auth/webauthn-lib), [HttpSoft HTTP Message](https://github.com/httpsoft/http-message), and [PSR](https://www.php-fig.org/psr/) (MIT). See [Core composer.lock](apps/backend/composer.lock) for the full list of versions, licenses, and source repositories.
- Commercial uses [Symfony](https://github.com/symfony), [Doctrine](https://github.com/doctrine), [Monolog](https://github.com/Seldaek/monolog) and [WebAuthn](https://github.com/web-auth/webauthn-lib) (MIT). See [Commercial composer.lock](apps/control-plane/composer.lock) for the full list of versions, licenses, and source repositories.

## Runtime and tools

[Compose](compose.yaml), the [production overlay](compose.prod.yaml), the [Core](apps/backend/docker/Dockerfile) and [Commercial](apps/control-plane/docker/Dockerfile) Dockerfiles define which services and tools are installed. For a release, keep the license files in `vendor/` and the package notices inside the actual images. Image tags alone do not describe the operating system packages or the options used to build a binary.

| Component | Role and upstream terms |
| --- | --- |
| [PHP 8.3](https://www.php.net/license/3_01.txt), [FrankenPHP 1.14.2](https://github.com/php/frankenphp/blob/v1.14.2/LICENSE), [Caddy 2.11.9](https://github.com/caddyserver/caddy/blob/v2.11.9/LICENSE), [Composer](https://github.com/composer/composer) | PHP License 3.01, MIT, Apache-2.0 and MIT respectively. Composer installs dependencies. |
| [PostgreSQL](https://www.postgresql.org/about/licence/), [gosu 1.20](https://github.com/tianon/gosu/blob/29b939aa5bd4dc588af765b8248f6e39150d2565/LICENSE), [jq](https://github.com/jqlang/jq/blob/master/COPYING) | Databases, container startup and [backup worker](infra/backup/Dockerfile). The [PostgreSQL image](infra/postgres/Dockerfile) includes the gosu license (Apache-2.0), [Go](https://go.dev/LICENSE), [moby/sys/user](https://github.com/moby/sys/blob/user/v0.4.1/LICENSE) and [x/sys](https://github.com/golang/sys/blob/v0.1.0/LICENSE) notices, `go.mod` and `go.sum` under `/usr/local/share/licenses/gosu/`. |
| [Redis 8](https://redis.io/legal/licenses/) | Transient state. Redis offers RSALv2, SSPLv1 or AGPLv3 for this series. |
| [SeaweedFS](https://github.com/seaweedfs/seaweedfs/blob/master/LICENSE), [Mailpit](https://github.com/axllent/mailpit/blob/develop/LICENSE) | Optional [S3 storage](compose.s3.yaml) (Apache-2.0) and local mail capture (MIT) |
| [FFmpeg and ffprobe](https://ffmpeg.org/legal.html) | Core uses Debian 13’s `ffmpeg` package built with `--enable-gpl`. Both `ffmpeg -L` and `ffprobe -L` report GPL-2.0-or-later. The package notices are in `/usr/share/doc/ffmpeg/copyright` and GPL v2 is in `/usr/share/common-licenses/GPL-2`. Check `ffmpeg -buildconf` when updating the image. |
| [LiveKit Server](https://github.com/livekit/livekit), [coturn](https://github.com/coturn/coturn/blob/master/LICENSE) | Optional call server (Apache-2.0) and TURN relay (BSD-3-Clause) |
| [Prometheus](https://github.com/prometheus/prometheus), [Alertmanager](https://github.com/prometheus/alertmanager), [Grafana](https://grafana.com/licensing/), [PostgreSQL](https://github.com/prometheus-community/postgres_exporter), [Redis](https://github.com/oliver006/redis_exporter) and [node](https://github.com/prometheus/node_exporter) exporters, [Python](https://docs.python.org/3/license.html) | [Optional monitoring stack](compose.observability.yaml). Grafana OSS uses AGPLv3. Python runs the local [alert receiver](infra/observability/alert-sink/server.py). |
| [Docker CLI](https://github.com/docker/cli), [libfaketime](https://github.com/wolfcw/libfaketime) | [Provisioning worker](infra/provisioner/Dockerfile.worker) and [isolated billing time tests](compose.billing-clock.yaml), respectively |
| [.NET 10](https://github.com/dotnet/runtime), [Windows Forms](https://github.com/dotnet/winforms), Windows APIs | [Desktop agent](apps/agent/Agent/Platform.Agent.csproj), [service](apps/agent/Service/Platform.Service.csproj) and [local HTTPS proxy](scripts/vmware/HostHttpsProxy/HostHttpsProxy.csproj) |

### Server modules and distribution checks

Core and Commercial production images ship the [shared FrankenPHP notices](infra/licenses/frankenphp.txt) at `/usr/local/share/licenses/frankenphp.txt`. They include versions, source links and original notices from the modules listed by `frankenphp build-info`. These include [Mercure 1.1.9](https://github.com/dunglas/mercure/tree/v1.1.9) and its [Caddy module](https://github.com/dunglas/mercure/tree/v1.1.9/caddy) under [AGPL-3.0 with the Mercure Library Exception](https://mercure.rocks/docs/hub/license), and [Vulcain 1.4.6](https://github.com/dunglas/vulcain/blob/v1.4.6/COPYRIGHT) under [AGPL-3.0](https://github.com/dunglas/vulcain/blob/v1.4.6/LICENSE). These modules are compiled into the server. Caddy configuration controls which handlers run. The PHP license and bundled extension notices are in `/usr/src/php.tar.xz`. Debian package notices are under `/usr/share/doc/`.

Compose supplies `infra/licenses` automatically. When building directly from the repository root, pass `--build-context server-notices=infra/licenses` for Core target `prod` and Commercial targets `app` or `dev`. [Refresh and check the notices](scripts/documentation/README.en.md#server-notices) when updating the server. CI checks the module inventory, the packaged file and the license identifiers and texts of all installed Composer packages.

### Tools and external services

TypeScript, Vite, Vitest, ESLint, Playwright, axe-core, PHP tools, DBML, Mermaid and Pyright are build or verification dependencies. See the [documentation lockfile](scripts/documentation/package-lock.json) and the application lockfiles. The `khroma@2.1.0` documentation dependency ships its [MIT license](https://github.com/fabiospampinato/khroma/blob/master/license) separately from its package metadata.

The [optional analytics adapters](apps/frontend/public/metrics-frame.js) load remote provider code under the [Commercial analytics settings](docs/architecture/COMMERCIAL_CONTROL_PLANE.en.md#publications-and-website-statistics). Payment, SMTP and external identity providers, and any GeoIP databases supplied by the operator have their own service and data terms.
