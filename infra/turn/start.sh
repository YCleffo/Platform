#!/bin/sh
set -eu
umask 077

# LiveKit issues short-lived credentials for these listeners. Keep the shared key out of argv.
case "${LIVEKIT_TURN_SHARED_SECRET:-}" in
  *[!A-Za-z0-9_-]*|'') echo 'Invalid TURN credential configuration' >&2; exit 1 ;;
esac
if [ "${#LIVEKIT_TURN_SHARED_SECRET}" -lt 32 ]; then
  echo 'TURN secret must contain at least 32 characters' >&2
  exit 1
fi
case "${LIVEKIT_TURN_HOST:-}" in
  *[!A-Za-z0-9.-]*|'') echo 'Invalid TURN hostname' >&2; exit 1 ;;
esac
for address in "${LIVEKIT_NODE_IP:-}" "${LIVEKIT_TURN_PUBLIC_IP:-}"; do
  case "$address" in
    *[!0-9.]*|'') echo 'Calls require IPv4 addresses for LiveKit and TURN' >&2; exit 1 ;;
  esac
done
for port in "$LIVEKIT_TURN_UDP_PORT" "$LIVEKIT_TURN_TLS_PORT" "$LIVEKIT_RELAY_MIN_PORT" "$LIVEKIT_RELAY_MAX_PORT"; do
  case "$port" in
    *[!0-9]*|'') echo 'Invalid TURN port' >&2; exit 1 ;;
  esac
done
if [ "$LIVEKIT_RELAY_MIN_PORT" -gt "$LIVEKIT_RELAY_MAX_PORT" ]; then
  echo 'Invalid TURN relay range' >&2
  exit 1
fi
if [ ! -r /run/turn/key.pem ] || [ ! -r /run/turn/cert.pem ]; then
  echo 'TURN TLS certificate and key must be readable' >&2
  exit 1
fi

cat > /tmp/turnserver.conf <<EOF
realm=$LIVEKIT_TURN_HOST
use-auth-secret
static-auth-secret=$LIVEKIT_TURN_SHARED_SECRET
listening-port=$LIVEKIT_TURN_UDP_PORT
tls-listening-port=$LIVEKIT_TURN_TLS_PORT
cert=/run/turn/cert.pem
pkey=/run/turn/key.pem
external-ip=$LIVEKIT_TURN_PUBLIC_IP
min-port=$LIVEKIT_RELAY_MIN_PORT
max-port=$LIVEKIT_RELAY_MAX_PORT
no-cli
no-dtls
no-tcp-relay
no-multicast-peers
denied-peer-ip=0.0.0.0-255.255.255.255
denied-peer-ip=::-ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff
allowed-peer-ip=$LIVEKIT_NODE_IP
pidfile=/tmp/turnserver.pid
log-file=stdout
simple-log
EOF
unset LIVEKIT_TURN_SHARED_SECRET
exec turnserver -c /tmp/turnserver.conf
