#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

# Starts the TLS proxy (Caddy, as the container `proxy`) from /tmp/tls/Caddyfile.
#
# On some runners something else holds port 443 for a while and Caddy exits with
# "address already in use". This says who holds it and tries again, instead of
# leaving the job to wait for a proxy that is gone.

set -euo pipefail

max_attempts=10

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
