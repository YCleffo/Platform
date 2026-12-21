# Mailpit embeds Go and x/net. Alpine upgrades cover the OS libraries separately.
FROM axllent/mailpit:v1.35.1@sha256:1f1a10999bb1ff72519f4d2693b1e08d878dd90f3beeb6abb5ecf1889f960721

RUN apk upgrade --no-cache libcrypto3 libssl3 busybox busybox-binsh ssl_client \
    && test "$(apk version -t "$(apk info -v libcrypto3 | sed 's/^libcrypto3-//')" '3.5.10-r0')" != '<' \
    && test "$(apk version -t "$(apk info -v libssl3 | sed 's/^libssl3-//')" '3.5.10-r0')" != '<' \
    && for package in busybox busybox-binsh ssl_client; do \
        version="$(apk info -v "$package" | sed "s/^$package-//")"; \
        test -n "$version" && test "$(apk version -t "$version" '1.37.0-r32')" != '<' || exit 1; \
    done
