#!/usr/bin/env bash
# Builds the site the integration tests run against, in an empty directory.
#
# Needs wp-cli, an empty MariaDB database and a running Meilisearch, and in the
# environment: WP_PATH (the site's directory), SITE_URL, DB_HOST, DB_NAME,
# DB_USER, DB_PASSWORD, MEILI_HOST and MEILI_KEY.
set -euo pipefail

: "${WP_PATH:?}" "${SITE_URL:?}" "${DB_HOST:?}" "${DB_NAME:?}" "${DB_USER:?}" "${MEILI_HOST:?}" "${MEILI_KEY:?}"

site="$(cd "$(dirname "$0")" && pwd)"
plugin="$(cd "$site/../../.." && pwd)"
wp() { command wp --path="$WP_PATH" "$@"; }

# WordPress, in French: the listing cases are written with French names
wp core download --version="${WP_VERSION:-7.1.5}"
wp config create --dbhost="$DB_HOST" --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="${DB_PASSWORD:-}" --extra-php <<'PHP'
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', true);
define('DISABLE_WP_CRON', true);
PHP
# Constants, not environment variables: the unit suite the tests run reads the environment first
wp config set MEILI_HOST "$MEILI_HOST"
wp config set MEILI_KEY "$MEILI_KEY" --quiet
wp core install --url="$SITE_URL" --title='MeiliScout' --admin_user=admin --admin_password="$(openssl rand -hex 16)" --admin_email=admin@example.com --skip-email
wp language core install fr_FR --activate
wp rewrite structure '/%postname%/'
wp option update timezone_string Europe/Paris
wp option update date_format 'j F Y'

mkdir -p "$WP_PATH/wp-content/mu-plugins"
cp "$site"/mu-plugins/*.php "$WP_PATH/wp-content/mu-plugins/"
ln -s "$plugin" "$WP_PATH/wp-content/plugins/meiliscout"

wp plugin install polylang --version=3.8.10
wp plugin install advanced-custom-fields --version=6.8.10
wp plugin install meta-box --version=5.15.2
# The SEO plugins stay inactive: the tests activate them one at a time. Each is
# activated once first, so that its activation has set it up.
wp plugin install wordpress-seo --version=28.6
wp plugin install seo-by-rank-math --version=1.0.280
wp plugin install wp-seopress --version=10.3
wp plugin install all-in-one-seo-pack --version=5.0.3
wp plugin activate meiliscout advanced-custom-fields meta-box polylang
for seo in wordpress-seo seo-by-rank-math wp-seopress all-in-one-seo-pack; do
    wp plugin activate "$seo"
    wp plugin deactivate "$seo"
done

# --use-include: eval() would refuse the files' declare(strict_types=1)
wp eval-file "$site/listing-pages.php" --user=1 --use-include
wp eval-file "$site/settings.php" --use-include
wp eval-file "$site/generate-content.php" --user=1 --use-include
wp eval-file "$site/query-fixtures.php" --user=1 --use-include
wp eval-file "$site/project-leads.php" --user=1 --use-include
wp eval-file "$site/languages-polylang.php" --user=1 --use-include
# The listing block of a translated page is registered when the page is saved with its language
wp eval-file "$site/translated-blocks.php" --user=1 --use-include
wp eval-file "$site/seo-plugins.php" --use-include
active="$(wp option get active_plugins --format=json)"
wp plugin activate wordpress-seo seo-by-rank-math wp-seopress all-in-one-seo-pack
wp rewrite flush
wp option update active_plugins "$active" --format=json

wp meiliscout index --clear
for _ in $(seq 1 120); do
    pending=$(curl -fsS -H "Authorization: Bearer $MEILI_KEY" "$MEILI_HOST/tasks?statuses=enqueued,processing&limit=1" | jq .total)
    [ "$pending" = 0 ] && break
    sleep 2
done
wp meiliscout status
