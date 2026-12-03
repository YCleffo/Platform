# Apply Alpine OpenSSL and BusyBox security fixes to the pinned Mailpit base.
FROM axllent/mailpit:v1.34.1@sha256:1c0beb8db617aa61841cfcbb166529a6c246f606059038e3b0bf08d609fbfb3d

RUN apk upgrade --no-cache libcrypto3 libssl3 busybox busybox-binsh ssl_client \
    && test "$(apk version -t "$(apk info -v libcrypto3 | sed 's/^libcrypto3-//')" '3.5.10-r0')" != '<' \
    && test "$(apk version -t "$(apk info -v libssl3 | sed 's/^libssl3-//')" '3.5.10-r0')" != '<' \
    && for package in busybox busybox-binsh ssl_client; do \
        version="$(apk info -v "$package" | sed "s/^$package-//")"; \
        test -n "$version" && test "$(apk version -t "$version" '1.37.0-r32')" != '<' || exit 1; \
    done
