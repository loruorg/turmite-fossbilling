#!/usr/bin/env bash
# A FOSSBilling for the end-to-end tests, on a Linux host with Docker. All containers use the host network.
#
#   shop.sh up          install it with demo data (about 1 minute)
#   shop.sh deploy      unpack dist/turmite.zip into it, as the extension directory of FOSSBilling does
#   shop.sh fpm on|off  use the code path of PHP-FPM, where ipn.php answers before it processes an IPN
#   shop.sh down        remove the containers and their data
#
# Settings: SHOP_NAME (default tm-fossbilling), SHOP_PORT (default 18520), FOSSBILLING (default 0.8.9).
# FOSSBilling gets SHOP_PORT, and MariaDB gets the next port.
set -euo pipefail

NAME=${SHOP_NAME:-tm-fossbilling}
PORT=${SHOP_PORT:-18520}
VERSION=${FOSSBILLING:-0.8.9}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SITE=http://localhost:$PORT

php() { docker exec -i -u www-data "$NAME" php "$@"; }

case ${1:-} in
up)
	"$0" down
	docker run -d --label fleet=1 --name "$NAME-db" --network host --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=shop \
		-e MARIADB_DATABASE=fossbilling mariadb:11.4 --port=$((PORT + 1)) --bind-address=127.0.0.1 --innodb-flush-log-at-trx-commit=0 >/dev/null
	docker run -d --label fleet=1 --name "$NAME" --network host --entrypoint sh "fossbilling/fossbilling:$VERSION" -c \
		"sed -i 's/^Listen 80\$/Listen 127.0.0.1:$PORT/' /etc/apache2/ports.conf; sed -i 's/:80>/:$PORT>/' /etc/apache2/sites-available/*.conf
		echo 'ServerName localhost' >>/etc/apache2/apache2.conf; exec apache2-foreground" >/dev/null
	for _ in $(seq 90); do
		sleep 1
		docker exec "$NAME-db" mariadb -h127.0.0.1 -P$((PORT + 1)) -uroot -pshop -e 'select 1' fossbilling >/dev/null 2>&1 &&
			curl -fsS -o /dev/null -m 5 "$SITE/install/install.php" 2>/dev/null && break
	done
	curl -sS -m 120 -c /dev/null "$SITE/install/install.php?a=install" -d error_reporting=0 --data-urlencode "system_url=$SITE/" -d currency_code=USD \
		-d database_hostname=127.0.0.1 -d database_port=$((PORT + 1)) -d database_name=fossbilling -d database_username=root -d database_password=shop \
		-d admin_name=Demo -d admin_email=admin@example.com -d admin_password=Turmite-testbed-only-1 -o "${TMPDIR:-/tmp}/$NAME-install.html"
	docker exec "$NAME" sh -c 'test -s config.php' || { echo "The installation failed: ${TMPDIR:-/tmp}/$NAME-install.html" >&2; exit 1; }
	# The tests make more orders than the rate limit allows.
	docker exec "$NAME" sh -c "php -r '\$c = require \"config.php\"; \$c[\"rate_limiter\"][\"enabled\"] = false; file_put_contents(\"config.php\", \"<?php return \" . var_export(\$c, true) . \";\");' && rm -rf install"
	php <"$ROOT/tests/e2e/seed.php"
	;;
deploy)
	docker exec "$NAME" rm -rf library/Payment/Adapter/Turmite
	docker exec "$NAME" mkdir library/Payment/Adapter/Turmite
	docker cp -q "$ROOT/dist/turmite.zip" "$NAME:/tmp/turmite.zip"
	docker exec "$NAME" unzip -q /tmp/turmite.zip -d library/Payment/Adapter/Turmite
	docker exec "$NAME" chown -R www-data:www-data library/Payment/Adapter/Turmite
	docker exec "$NAME" sh -c 'kill -USR1 1'
	;;
fpm)
	docker exec "$NAME" sh -c "echo '<?php function fastcgi_finish_request(): bool { return true; }' >/tmp/fpm.php"
	[ "${2:-on}" = on ] && value='php_value auto_prepend_file /tmp/fpm.php' || value=''
	docker exec "$NAME" sh -c "echo '$value' >/etc/apache2/conf-enabled/fpm.conf && kill -USR1 1"
	sleep 2
	;;
down) docker rm -fv "$NAME" "$NAME-db" >/dev/null 2>&1 || true ;;
*)
	sed -n '2,11p' "$0"
	exit 2
	;;
esac
