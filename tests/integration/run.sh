#!/usr/bin/env sh
# Integration smoke test: WordPress + WooCommerce + this plugin in Podman (or Docker with ENGINE=docker).
# The Carbon API is replaced by tests/integration/mu-plugins/carbon-pay-fake-api.php.
#
#   tests/integration/run.sh            # runs and tears down
#   KEEP=1 tests/integration/run.sh     # leaves the stack up on http://localhost:8099 (admin / admin)
#   WC_ZIP=/path/woocommerce.zip …       # install WooCommerce from a local zip (no wordpress.org access)
set -eu

ENGINE=${ENGINE:-podman}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
POD=cpw
PORT=${PORT:-8099}
URL="http://localhost:$PORT"
DB_IMAGE=${DB_IMAGE:-docker.io/library/mysql:8.4.13}
WP_IMAGE=${WP_IMAGE:-docker.io/library/wordpress:php8.3-apache}
CLI_IMAGE=${CLI_IMAGE:-docker.io/library/wordpress:cli-php8.3}
# WooCommerce 11 needs more than the 128 MB the CLI image allows.
WPCLI="php -d memory_limit=512M /usr/local/bin/wp"

cleanup() {
    if [ "${KEEP:-0}" != "1" ]; then
        $ENGINE pod rm -f $POD >/dev/null 2>&1 || true
        $ENGINE volume rm -f cpw-html >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT
cleanup

DB_ENV="-e WORDPRESS_DB_HOST=127.0.0.1 -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD=root -e WORDPRESS_DB_NAME=wp"
MOUNTS="-v cpw-html:/var/www/html -v $ROOT:/var/www/html/wp-content/plugins/carbon-pay-for-woocommerce:ro,z -v $ROOT/tests/integration/mu-plugins:/var/www/html/wp-content/mu-plugins:ro,z"

$ENGINE pod create --name $POD -p "$PORT:80" >/dev/null
$ENGINE run -d --pod $POD --name cpw-db -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wp "$DB_IMAGE" >/dev/null
$ENGINE run -d --pod $POD --name cpw-wp $DB_ENV $MOUNTS "$WP_IMAGE" >/dev/null

wp() {
    $ENGINE run --rm --pod $POD --user 33:33 $DB_ENV $MOUNTS "$CLI_IMAGE" $WPCLI "$@"
}

echo "waiting for WordPress files and database…"
i=0
# `wp core is-installed` exits 1 on an empty database (possibly with PHP warnings), and prints
# an "Error:" line while wp-config.php is missing or MySQL is still starting.
db_ready() {
    out=$(wp core is-installed 2>&1) && return 0
    ! echo "$out" | grep -q 'Error:'
}
until db_ready; do
    i=$((i + 1)); [ $i -gt 60 ] && { echo "database did not come up"; exit 1; }
    sleep 3
done

wp core install --url="$URL" --title="فروشگاه موبایل" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email >/dev/null
wp rewrite structure '/%postname%/' >/dev/null
if [ -n "${WC_ZIP:-}" ]; then
    $ENGINE run --rm --pod $POD --user 33:33 $DB_ENV $MOUNTS -v "$WC_ZIP:/tmp/woocommerce.zip:ro,z" "$CLI_IMAGE" \
        $WPCLI plugin install /tmp/woocommerce.zip --activate >/dev/null
else
    wp plugin install woocommerce --activate >/dev/null
fi
echo "$(wp plugin get woocommerce --field=version) WooCommerce installed"
wp option update woocommerce_coming_soon no >/dev/null   # new stores hide their pages from visitors

# A GSMPay 1.x installation to migrate from.
wp option update woocommerce_WC_GSMPay_settings '{"enabled":"yes","title":"جی‌اس‌ام پی","description":"x","merchant_code":"MRC-LEGACY"}' --format=json >/dev/null
wp plugin activate carbon-pay-for-woocommerce >/dev/null

wp eval-file wp-content/plugins/carbon-pay-for-woocommerce/tests/integration/smoke.php setup > /tmp/cpw-setup.log 2>&1 || { grep -v HTTP_HOST /tmp/cpw-setup.log; exit 1; }
grep -v HTTP_HOST /tmp/cpw-setup.log
CALLBACK=$(sed -n 's/^callback //p' /tmp/cpw-setup.log)

# Carbon's orders:webhook: plain GET, no Accept: text/html, status=failed (backend issue #8).
BODY=$(curl -sS -H 'Accept: */*' "$(echo "$CALLBACK" | sed "s#^http://localhost:$PORT#$URL#")")
echo "webhook response: $BODY"
case "$BODY" in
    *'"outcome":"paid"'*) echo "PASS webhook answered JSON outcome=paid" ;;
    *) echo "FAIL webhook response"; exit 1 ;;
esac

wp eval-file wp-content/plugins/carbon-pay-for-woocommerce/tests/integration/smoke.php after-callback

# Browser requests: a return without the order key, then paying from the emailed pay-for-order link.
wp eval-file wp-content/plugins/carbon-pay-for-woocommerce/tests/integration/smoke.php browser > /tmp/cpw-browser.log 2>&1 || { cat /tmp/cpw-browser.log; exit 1; }
field() { sed -n "s/^$1 //p" /tmp/cpw-browser.log; }
HTML='Accept: text/html,application/xhtml+xml'

headers=$(curl -sS -o /dev/null -D - -H "$HTML" "$(field keyless_url)")
location=$(echo "$headers" | sed -n 's/^[Ll]ocation: *//p' | tr -d '\r')
case "$headers" in
    *"$(field keyless_key)"*) echo "FAIL keyless return leaks the order key: $location"; exit 1 ;;
    *"order-received"*) echo "FAIL keyless return leaks the order page: $location"; exit 1 ;;
    *) echo "PASS keyless return goes to a neutral page ($location)" ;;
esac

jar=$(mktemp)
page=$(curl -sS -b "$jar" -c "$jar" -H "$HTML" "$(field pay_url)")
nonce=$(echo "$page" | sed -n 's/.*name="woocommerce-pay-nonce" value="\([^"]*\)".*/\1/p' | head -1)
[ -n "$nonce" ] || { echo "FAIL order-pay form not found"; echo "$page" | head -c 2000; exit 1; }
location=$(curl -sS -o /tmp/cpw-pay.html -D - -b "$jar" -c "$jar" -H "$HTML" "$(field pay_url)" \
    --form-string "woocommerce-pay-nonce=$nonce" --form-string woocommerce_pay=1 --form-string payment_method=WC_Carbon_Pay \
    --form-string terms=1 --form-string carbon_mobile=09121234567 --form-string carbon_national_code=0012345679 | sed -n 's/^[Ll]ocation: *//p')
rm -f "$jar"
case "$location" in
    *order-pay*) echo "PASS order-pay form accepted" ;;
    *) echo "FAIL order-pay form refused: $(sed -n '/woocommerce-error/,/<\/ul>/p' /tmp/cpw-pay.html | head -20)"; exit 1 ;;
esac
wp eval-file wp-content/plugins/carbon-pay-for-woocommerce/tests/integration/smoke.php after-browser "$(field pay_id)" "$(field keyless_id)"

# Front-end smoke: the plugin must not break the storefront or admin.
code=$(curl -sS -o /dev/null -w '%{http_code}' "$URL/")
[ "$code" = "200" ] && echo "PASS storefront 200" || { echo "FAIL storefront $code"; exit 1; }

echo "integration smoke test passed"
