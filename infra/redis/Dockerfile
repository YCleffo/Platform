# Apply Alpine OpenSSL and BusyBox security fixes to the pinned Redis 8 base.
FROM redis:8-alpine@sha256:5af80107c1eeecb484a2269b80a26d12bfa6521787da4663bd9f19f60a163483

RUN apk upgrade --no-cache libcrypto3 libssl3 busybox busybox-binsh ssl_client \
    && apk --no-network --repositories-file /dev/null info --exists \
        'libcrypto3>=3.5.10-r0' 'libssl3>=3.5.10-r0' \
        'busybox>=1.37.0-r31' 'busybox-binsh>=1.37.0-r31' 'ssl_client>=1.37.0-r31'
