# Keep Mailpit v1.34.1 unchanged; apply Alpine OpenSSL security updates
# for CVE-2026-107494 and CVE-2026-124709 until the upstream base image rebuilds.
FROM axllent/mailpit:v1.34.1@sha256:1c0beb8db617aa61841cfcbb166529a6c246f606059038e3b0bf08d609fbfb3d

RUN apk upgrade --no-cache libcrypto3 libssl3 \
    && test "$(apk version -t "$(apk info -v libcrypto3 | sed 's/^libcrypto3-//')" '3.5.10-r0')" != '<' \
    && test "$(apk version -t "$(apk info -v libssl3 | sed 's/^libssl3-//')" '3.5.10-r0')" != '<'
