#!/usr/bin/env bash
#
# Sets up and starts the WordPress site the browser tests run against, on the
# runner's own PHP and MySQL. Starting wp-env's containers took about 70
# seconds of each end-to-end run; this takes a few.
#
# The site matches .wp-env.test.json: WordPress from the 7.2 branch of
# github.com/WordPress/WordPress, the plugin linked in from the checkout, the
# e2e must-use plugins (mail capture included), the loud test theme, WP_DEBUG
# on, and pretty permalinks (without them url_to_postid() answers 0 and the
# embed test fails).
#
# Usage: .github/scripts/start-e2e-site.sh <site-dir> <url>
# Needs `wp` on PATH (.github/scripts/install-tool.sh wp), MySQL on
# 127.0.0.1 with root/root (the runner's), and WP_PASSWORD: the administrator's
# password, which the tests read from the same variable. The database
# socdis_e2e is dropped and created again. The server keeps running after the
# script ends; its log is <site-dir>.log.
#
# @since 2.3.0

set -euo pipefail

site="${1:?usage: start-e2e-site.sh <site-dir> <url>}"
url="${2:?usage: start-e2e-site.sh <site-dir> <url>}"
: "${WP_PASSWORD:?WP_PASSWORD is not set}"
repo="$(git rev-parse --show-toplevel)"
db="socdis_e2e"

[[ "${url}" =~ ^http://(localhost|127\.0\.0\.1):([0-9]+)$ ]] || { echo "start-e2e-site: expected http://localhost:<port>, not ${url}" >&2; exit 1; }
port="${BASH_REMATCH[2]}"

mysql --host=127.0.0.1 --protocol=tcp --user=root --password=root \
	--execute="DROP DATABASE IF EXISTS \`${db}\`; CREATE DATABASE \`${db}\`;"

rm -rf "${site}"
git clone --quiet --depth 1 --branch 7.2-branch https://github.com/WordPress/WordPress.git "${site}"
rm -rf "${site}/.git"

wp() {
	command wp --path="${site}" "$@"
}

wp config create --dbname="${db}" --dbuser=root --dbpass=root --dbhost=127.0.0.1 --skip-check --quiet
wp config set WP_DEBUG true --raw --quiet
wp config set WP_DEBUG_LOG true --raw --quiet
wp config set WP_DEBUG_DISPLAY false --raw --quiet
wp config set SCRIPT_DEBUG false --raw --quiet
wp core install --url="${url}" --title="Social Dispatch e2e" --admin_user=admin \
	--admin_password="${WP_PASSWORD}" --admin_email=admin@example.org --skip-email --quiet
wp rewrite structure '/%postname%/' --quiet

mkdir -p "${site}/wp-content/mu-plugins"
cp "${repo}/tests/e2e/mu-plugins/"*.php "${site}/wp-content/mu-plugins/"
ln -s "${repo}" "${site}/wp-content/plugins/social-dispatch"
# Installed, not active: the specs that need it turn it on and put the
# default theme back (tests/e2e/specs/theme-styles.spec.js).
ln -s "${repo}/tests/e2e/loud-theme" "${site}/wp-content/themes/socdis-loud"
wp plugin activate social-dispatch --quiet

# Several workers, because the editor sends requests side by side.
(PHP_CLI_SERVER_WORKERS=4 nohup php -S "127.0.0.1:${port}" -t "${site}" > "${site}.log" 2>&1 &)
for _ in $(seq 1 30); do
	if curl --fail --silent --output /dev/null "${url}/wp-login.php"; then
		echo "start-e2e-site: ${url} is up"
		exit 0
	fi
	sleep 1
done
echo "start-e2e-site: the site did not start" >&2
cat "${site}.log" >&2
exit 1
