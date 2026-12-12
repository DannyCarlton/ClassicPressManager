# Classic Command in a container: PHP 8.3 with Apache.
#
#   docker build -t classiccommand .                                  the signed release matching lib/functions.php
#   docker build -t classiccommand --build-arg CPM_VERSION=1.3.2 .    a particular signed release
#   docker build -t classiccommand --build-arg CPM_VERSION=local .    this folder's files as they are (testing)
#
# A release build downloads classiccommand-X.zip (classicpressmanager-X.zip up to 1.3.4) and
# its .sig from the GitHub release page and stops unless the signature matches
# lib/release-key.php in this folder, so the image holds only code signed with the release
# key. See README, "Running in Docker".

FROM php:8.3-apache AS base
# zip: building the agent download; pdo_mysql: MariaDB/MySQL storage; opcache: speed.
# Already built in: sodium, curl, openssl, pdo_sqlite, tokenizer, mbstring.
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends libzip-dev; \
	rm -rf /var/lib/apt/lists/*; \
	docker-php-ext-install -j"$(nproc)" zip pdo_mysql opcache; \
	cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
	printf 'expose_php = Off\nmax_execution_time = 0\nmemory_limit = 256M\n' > "$PHP_INI_DIR/conf.d/cpm.ini"; \
	php -r 'foreach (["sodium","zip","curl","pdo_sqlite","pdo_mysql","tokenizer","openssl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing PHP extension $e\n"); exit(1); } }'; \
	command -v runuser || command -v su

FROM base AS source
ARG CPM_VERSION=""
ARG CPM_REPO="DannyCarlton/ClassicCommand"
COPY . /build/context
RUN php /build/context/docker/fetch-release.php /build/context /build/out "$CPM_VERSION" "$CPM_REPO"

FROM base
COPY --from=source /build/out/ /var/www/html/
COPY docker/apache-cpm.conf /etc/apache2/conf-available/cpm.conf
COPY docker/apache-proxy.conf /etc/apache2/conf-available/cpm-proxy.conf
COPY docker/entrypoint.sh /usr/local/bin/cpm-entrypoint
# The manager's files belong to root, so the web server can't change them; only the data
# folder (a volume) is writable. Setup writes config.php into the volume through a link.
# php:apache leaves /var/www/html at mode 1777, which would let www-data add files to the
# web root, so it goes back to 755.
# The health check (below) asks for the page every 2 minutes; those requests are left out
# of the access log so they don't bury real visits and alerts in docker compose logs.
RUN set -eux; \
	chown -R root:root /var/www/html; \
	chmod 755 /var/www/html; \
	mkdir -p /var/www/html/data; \
	chown www-data:www-data /var/www/html/data; \
	ln -s data/config.php /var/www/html/config.php; \
	sed -i 's/\r$//' /usr/local/bin/cpm-entrypoint /etc/apache2/conf-available/cpm.conf /etc/apache2/conf-available/cpm-proxy.conf; \
	chmod 755 /usr/local/bin/cpm-entrypoint; \
	sed -i 's#^\([[:space:]]*CustomLog .* combined\)$#\1 env=!cpm_health#' /etc/apache2/sites-available/000-default.conf; \
	grep -q 'env=!cpm_health' /etc/apache2/sites-available/000-default.conf; \
	a2enconf cpm

LABEL org.opencontainers.image.title="Classic Command" \
	org.opencontainers.image.description="Watch, protect and update ClassicPress sites from one page" \
	org.opencontainers.image.source="https://github.com/DannyCarlton/ClassicCommand" \
	org.opencontainers.image.licenses="GPL-2.0-or-later" \
	org.opencontainers.image.authors="Danny Carlton <https://dannycarlton.com>"

# CPM_DOCKER tells the manager it is in a container: it offers no self-update (pull the new
# image instead). CPM_CHECK_MINUTES: how often check.php runs (0 = never). CPM_BEHIND_PROXY:
# 1 when an HTTPS reverse proxy sits in front. CPM_NETWORK (not set here; docker-compose.yml):
# "local" or "public", where the computer running Docker is.
ENV CPM_DOCKER=1 \
	CPM_CHECK_MINUTES=15 \
	CPM_BEHIND_PROXY=0

VOLUME /var/www/html/data
EXPOSE 80
HEALTHCHECK --interval=2m --timeout=10s --start-period=30s CMD curl -fsS -o /dev/null -A cpm-healthcheck http://127.0.0.1/ || exit 1
ENTRYPOINT ["cpm-entrypoint"]
CMD ["apache2-foreground"]
