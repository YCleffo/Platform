# Mailpit embeds Go and x/net. Alpine upgrades cover the OS libraries separately.
FROM axllent/mailpit:v1.35.1@sha256:1f1a10999bb1ff72519f4d2693b1e08d878dd90f3beeb6abb5ecf1889f960721

RUN apk upgrade --no-cache libcrypto3 libssl3 busybox busybox-binsh ssl_client \
    && apk --no-network --repositories-file /dev/null info --exists \
        'libcrypto3>=3.5.10-r0' 'libssl3>=3.5.10-r0' \
        'busybox>=1.37.0-r32' 'busybox-binsh>=1.37.0-r32' 'ssl_client>=1.37.0-r32'
