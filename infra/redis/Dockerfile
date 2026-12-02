# Keep Redis 8 and its data format unchanged; apply Alpine OpenSSL security updates
# for CVE-2026-107494 and CVE-2026-124709 until the upstream base image rebuilds.
FROM redis:8-alpine@sha256:5af80107c1eeecb484a2269b80a26d12bfa6521787da4663bd9f19f60a163483

RUN apk upgrade --no-cache libcrypto3 libssl3 \
    && test "$(apk version -t "$(apk info -v libcrypto3 | sed 's/^libcrypto3-//')" '3.5.10-r0')" != '<' \
    && test "$(apk version -t "$(apk info -v libssl3 | sed 's/^libssl3-//')" '3.5.10-r0')" != '<'
