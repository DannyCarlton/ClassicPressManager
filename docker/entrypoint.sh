#!/bin/sh
# ClassicPress Manager container start-up (runs as root, then hands over to Apache,
# which serves the manager as www-data).
set -e

DATA=/var/www/html/data

# The data volume holds config.php (via the link /var/www/html/config.php), the stored
# sites and keys, and the log. Apache's user must be able to write it.
mkdir -p "$DATA"
chown -R www-data:www-data "$DATA"
chmod 750 "$DATA"

# Behind an HTTPS reverse proxy (Caddy, Traefik, nginx...), CPM_BEHIND_PROXY=1 tells PHP the
# page was reached over HTTPS, so the login cookie is marked secure and the page doesn't
# warn about plain HTTP. Only turn it on when the container is reachable through the proxy alone.
if [ "${CPM_BEHIND_PROXY:-0}" = "1" ]; then
	a2enconf -q cpm-proxy >/dev/null
else
	a2disconf -q cpm-proxy >/dev/null 2>&1 || true
fi

# The scheduled check (check.php) every CPM_CHECK_MINUTES minutes; 0 turns it off.
MINUTES="${CPM_CHECK_MINUTES:-15}"
case "$MINUTES" in
	''|*[!0-9]*) echo "CPM_CHECK_MINUTES must be a whole number of minutes; using 15." >&2; MINUTES=15 ;;
esac
if [ "$MINUTES" -gt 0 ]; then
	(
		set +e
		sleep 30
		while :; do
			if command -v runuser >/dev/null 2>&1; then
				runuser -u www-data -- php /var/www/html/check.php 2>&1 | sed 's/^/[scheduled check] /'
			else
				su -s /bin/sh -c 'php /var/www/html/check.php' www-data 2>&1 | sed 's/^/[scheduled check] /'
			fi
			sleep $((MINUTES * 60))
		done
	) &
fi

exec "$@"
