# Apply Alpine OpenSSL and BusyBox security fixes to the pinned Redis 8 base.
FROM redis:8-alpine@sha256:5af80107c1eeecb484a2269b80a26d12bfa6521787da4663bd9f19f60a163483

RUN apk upgrade --no-cache libcrypto3 libssl3 busybox busybox-binsh ssl_client \
    && test "$(apk version -t "$(apk info -v libcrypto3 | sed 's/^libcrypto3-//')" '3.5.10-r0')" != '<' \
    && test "$(apk version -t "$(apk info -v libssl3 | sed 's/^libssl3-//')" '3.5.10-r0')" != '<' \
    && for package in busybox busybox-binsh ssl_client; do \
        version="$(apk info -v "$package" | sed "s/^$package-//")"; \
        test -n "$version" && test "$(apk version -t "$version" '1.37.0-r31')" != '<' || exit 1; \
    done
