# Rebuild the privilege-drop helper with the pinned Go toolchain.
FROM --platform=$BUILDPLATFORM golang:1.27.5-trixie@sha256:9e90ede802d84ae4c908cea5ebd9751386bd5c925d94e51c45b38844341e4e50 AS gosu-builder

ARG TARGETOS
ARG TARGETARCH
ARG TARGETVARIANT

WORKDIR /src/gosu
RUN --mount=type=cache,target=/go/pkg/mod \
    --mount=type=cache,target=/root/.cache/go-build \
    curl --fail --location --retry 3 \
        https://codeload.github.com/tianon/gosu/tar.gz/29b939aa5bd4dc588af765b8248f6e39150d2565 \
        --output /tmp/gosu.tar.gz \
    && echo '2b70da8a5480fafedc16bb1fc91b572f064d03df736cbd91a616af2f1b66ab51  /tmp/gosu.tar.gz' | sha256sum --check - \
    && tar --extract --gzip --file /tmp/gosu.tar.gz --strip-components=1 \
    && go mod download \
    && go mod verify \
    && if [ "$TARGETARCH" = arm ]; then export GOARM="${TARGETVARIANT#v}"; fi \
    && CGO_ENABLED=0 GOOS="$TARGETOS" GOARCH="$TARGETARCH" GOTOOLCHAIN=local \
        go build -mod=readonly -trimpath -buildvcs=false -ldflags '-d -w' -o /out/gosu . \
    && mkdir -p /out/licenses/go \
    && cp LICENSE go.mod go.sum /out/licenses/ \
    && cp "$(go env GOROOT)/LICENSE" "$(go env GOROOT)/PATENTS" /out/licenses/go/ \
    && go list -m -f '{{if not .Main}}{{.Path}}@{{.Version}} {{.Dir}}{{end}}' all > /tmp/gosu-modules \
    && while read -r module dir; do \
        test -n "$dir" && test -s "$dir/LICENSE" || exit 1; \
        mkdir -p "/out/licenses/$module" || exit 1; \
        for file in LICENSE NOTICE PATENTS; do \
            if [ -f "$dir/$file" ]; then cp "$dir/$file" "/out/licenses/$module/" || exit 1; fi; \
        done; \
    done < /tmp/gosu-modules

FROM postgres:18.7-trixie@sha256:5bf055c7e002b432aea71501b03b09c53097f68e4456a87529efb48637fae579
# Keep the PostgreSQL 18 data directory and apply Debian package updates.
RUN apt-get -o APT::Update::Error-Mode=any -o Acquire::Retries=0 -o Acquire::http::No-Cache=true update \
    && apt-get -o Acquire::Retries=0 -o Acquire::http::No-Cache=true upgrade -y --no-install-recommends \
    && dpkg --compare-versions "$(dpkg-query -W -f='${Version}' apt)" ge '3.0.4' \
    && dpkg --compare-versions "$(dpkg-query -W -f='${Version}' zlib1g)" ge '1:1.3.dfsg+really1.3.1-1+deb13u1' \
    && rm -rf /var/lib/apt/lists/*
COPY --from=gosu-builder --chmod=0755 /out/gosu /usr/local/bin/gosu
COPY --from=gosu-builder /out/licenses/ /usr/local/share/licenses/gosu/
RUN test "$(gosu --version | cut -d ' ' -f 1)" = '1.20' \
    && test "$(gosu nobody id -u)" = "$(id -u nobody)"
