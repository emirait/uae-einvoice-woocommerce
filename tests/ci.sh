#!/usr/bin/env bash
# Starts a throwaway WordPress + WooCommerce in Docker with this plugin, and runs the integration tests.
#
#   tests/ci.sh [wordpress image tag] [woocommerce version | latest] [hpos | posts] [wordpress version]
#   tests/ci.sh php8.3-apache latest hpos
#   tests/ci.sh php7.4-apache 8.2.0 posts 6.4      (PHP 7.4 images stop at WordPress 6.1: core is updated to 6.4)
#
# Fails when a test fails or when the plugin leaves a PHP notice in debug.log. Everything is removed afterwards.
set -euo pipefail
export MSYS_NO_PATHCONV=1

WP_TAG="${1:-php8.3-apache}"
WC_VERSION="${2:-latest}"
STORAGE="${3:-hpos}"
WP_CORE="${4:-}"
WP_CLI_VERSION=2.12.0
ROOT="$(cd "$(dirname "$0")/.." && (pwd -W 2>/dev/null || pwd))"
N="eimci-$$"

cleanup() { docker rm -f "$N-wp" "$N-db" >/dev/null 2>&1 || true; docker network rm "$N" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker network create "$N" >/dev/null
docker run -d --name "$N-db" --network "$N" -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wp mariadb:10.11 >/dev/null
docker run -d --name "$N-wp" --network "$N" \
	-e WORDPRESS_DB_HOST="$N-db" -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD=root -e WORDPRESS_DB_NAME=wp \
	-e WORDPRESS_DEBUG=1 \
	-e WORDPRESS_CONFIG_EXTRA="define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false); define('AUTOMATIC_UPDATER_DISABLED', true); define('DISABLE_WP_CRON', true);" \
	-v "$ROOT:/var/www/html/wp-content/plugins/emirait-uae-einvoice:ro" \
	"wordpress:$WP_TAG" >/dev/null

for _ in $(seq 1 90); do docker exec "$N-db" mariadb -uroot -proot -e 'select 1' >/dev/null 2>&1 && break; sleep 2; done
for _ in $(seq 1 90); do docker exec "$N-wp" test -f /var/www/html/wp-config.php && break; sleep 2; done

PHAR="${TMPDIR:-/tmp}/wp-cli-$WP_CLI_VERSION.phar"
[ -s "$PHAR" ] || curl -sSL -o "$PHAR" "https://github.com/wp-cli/wp-cli/releases/download/v$WP_CLI_VERSION/wp-cli-$WP_CLI_VERSION.phar"
docker cp "$PHAR" "$N-wp:/usr/local/bin/wp"

wp() { docker exec -u www-data -w /var/www/html "$N-wp" php -d memory_limit=512M /usr/local/bin/wp "$@"; }

if [ -n "$WP_CORE" ]; then
	wp core download --version="$WP_CORE" --force --skip-content >/dev/null
fi
wp core install --url=http://localhost --title='CI Trading LLC' --admin_user=admin --admin_password=admin \
	--admin_email=admin@example.com --skip-email >/dev/null
if [ "$WC_VERSION" = latest ]; then
	wp plugin install woocommerce --activate >/dev/null
else
	wp plugin install woocommerce --version="$WC_VERSION" --activate >/dev/null
fi
wp option update woocommerce_default_country AE >/dev/null
wp plugin activate emirait-uae-einvoice >/dev/null
if [ "$STORAGE" = posts ]; then
	wp option update woocommerce_custom_orders_table_enabled no >/dev/null
else
	# Not every WooCommerce turns order tables on in a new shop: turn them on (the command is "cot" before 8.3).
	wp wc hpos enable >/dev/null 2>&1 || wp wc cot enable >/dev/null
fi
wp eval 'echo "WordPress " . get_bloginfo("version") . ", WooCommerce " . WC_VERSION . ", PHP " . PHP_VERSION . ", order tables (HPOS) " . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? "on" : "off" ) . "\n";'

wp eval-file wp-content/plugins/emirait-uae-einvoice/tests/integration/run.php 2> >(grep -v sendmail >&2)

if docker exec "$N-wp" sh -c 'grep -i "emirait" /var/www/html/wp-content/debug.log 2>/dev/null'; then
	echo "The plugin left PHP notices in debug.log (above)."
	exit 1
fi
echo "No PHP notices from the plugin."
