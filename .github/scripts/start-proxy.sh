#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

# Starts the TLS proxy (Caddy, as the container `proxy`) from /tmp/tls/Caddyfile.
#
# It listens on the addresses the names of the test servers point to, not on
# all of them: on some runners GitHub's own `outbound-proxy` holds port 443 of
# 127.0.0.2, and Caddy exits with "address already in use" when it asks for
# every address. Should a port be taken all the same, this says who holds it and
# tries again.

set -euo pipefail

max_attempts=10

# this machine, Docker's bridge, and the address a workflow gives its servers
addresses='127.0.0.1 172.17.0.1'
if grep -q '^0\{31\}1 ' /proc/net/if_inet6 2> /dev/null; then
	addresses+=' [::1]'
fi
for address in "${FEDERATION_IP:-}" "${INTEROP_ADDRESS:-}"; do
	[ -z "$address" ] || addresses+=" $address"
done
if [ "$(head -n 1 /tmp/tls/Caddyfile)" != '{' ]; then
	echo 'The Caddyfile does not start with its global options.' >&2
	exit 1
fi
sed -i "1a default_bind $addresses" /tmp/tls/Caddyfile
echo "The proxy listens on: $addresses"

for ((attempt = 1; attempt <= max_attempts; attempt++)); do
	docker run -d --name proxy --network host -v /tmp/tls:/tls:ro caddy:2 \
		caddy run --config /tls/Caddyfile --adapter caddyfile
	# Caddy binds its ports before it says this, and exits when it cannot
	for _ in $(seq 1 20); do
		if [[ "$(docker logs proxy 2>&1)" == *'serving initial configuration'* ]]; then
			echo "The proxy is up (attempt $attempt)."
			exit 0
		fi
		if [ "$(docker inspect -f '{{.State.Running}}' proxy)" != 'true' ]; then
			break
		fi
		sleep 0.5
	done

	output=$(docker logs proxy 2>&1)
	echo "$output"
	if [[ "$output" != *'address already in use'* ]]; then
		echo 'The proxy did not start, and not because a port is taken.' >&2
		exit 1
	fi
	echo "::warning::A port of the proxy is taken (attempt $attempt of $max_attempts)."
	sudo ss -tanp '( sport = :443 or sport = :8443 )' || true
	docker rm -f proxy > /dev/null
	sleep 6
done

echo 'The port stayed taken.' >&2
exit 1
