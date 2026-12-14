#!/usr/bin/env bash
#
# Prepares a WordPress checkout and its PHPUnit test library so the integration
# and security suites can run on the host's own PHP and MySQL, without Docker.
#
# CI uses this for the integration matrix because starting wp-env took about
# two minutes per cell for tests that run in two seconds. `npm run test:php`
# still runs the same suites inside wp-env for local work.
#
# Usage: bin/install-wp-tests.sh <wordpress-branch> [target-dir]
#   <wordpress-branch>  A branch of github.com/WordPress/WordPress, the built
#                       distribution: `7.1-branch`, `7.2-branch` or `master`.
#   [target-dir]        Where to put the files (default: $RUNNER_TEMP/wp-tests).
#
# Database settings come from the environment: WP_TESTS_DB_NAME
# (socdis_tests), WP_TESTS_DB_USER (root), WP_TESTS_DB_PASSWORD (root) and
# WP_TESTS_DB_HOST (127.0.0.1). The database is dropped and created again, so
# never point this at a database that holds real data.
#
# On success the last line printed is the test library's directory; export it
# as WP_TESTS_DIR and run `vendor/bin/phpunit -c phpunit-integration.xml.dist`.
#
# @since 0.2.0

set -euo pipefail

wp_branch="${1:?usage: install-wp-tests.sh <wordpress-branch> [target-dir]}"
target="${2:-${RUNNER_TEMP:-/tmp}/wp-tests}"

db_name="${WP_TESTS_DB_NAME:-socdis_tests}"
db_user="${WP_TESTS_DB_USER:-root}"
db_password="${WP_TESTS_DB_PASSWORD-root}"
db_host="${WP_TESTS_DB_HOST:-127.0.0.1}"

# The test library lives in wordpress-develop, whose branches are named after
# the release (`7.1`) where the built repository says `7.1-branch`, and whose
# main branch is `trunk` where the built repository says `master`.
case "${wp_branch}" in
	master)
		develop_branch="trunk"
		;;
	*-branch)
		develop_branch="${wp_branch%-branch}"
		;;
	*)
		echo "install-wp-tests: unsupported branch ${wp_branch}" >&2
		exit 1
		;;
esac

if [[ ! "${db_name}" =~ ^[A-Za-z0-9_]+$ ]]; then
	echo "install-wp-tests: WP_TESTS_DB_NAME may only contain letters, digits and underscores" >&2
	exit 1
fi

core_dir="${target}/wordpress"
develop_dir="${target}/wordpress-develop"
tests_dir="${develop_dir}/tests/phpunit"

rm -rf "${core_dir}" "${develop_dir}"
mkdir -p "${target}"

# Output goes to STDERR so the last line of STDOUT stays the test directory.
{
	git clone --quiet --depth 1 --branch "${wp_branch}" https://github.com/WordPress/WordPress.git "${core_dir}"

	# Only the test library is needed from wordpress-develop, not its copy of core.
	git clone --quiet --depth 1 --filter=blob:none --sparse --branch "${develop_branch}" https://github.com/WordPress/wordpress-develop.git "${develop_dir}"
	git -C "${develop_dir}" sparse-checkout set tests/phpunit/includes tests/phpunit/data
} >&2

mysql_args=( --host="${db_host}" --user="${db_user}" --protocol=tcp )
if [[ -n "${db_password}" ]]; then
	mysql_args+=( --password="${db_password}" )
fi
mysql "${mysql_args[@]}" --execute="DROP DATABASE IF EXISTS \`${db_name}\`; CREATE DATABASE \`${db_name}\`;" >&2

# The values are passed through the environment and written with var_export,
# so a password with quotes or slashes cannot break the PHP file.
# The single-quoted text below is PHP, not shell.
# shellcheck disable=SC2016
SOCDIS_ABSPATH="${core_dir}/" \
SOCDIS_DB_NAME="${db_name}" \
SOCDIS_DB_USER="${db_user}" \
SOCDIS_DB_PASSWORD="${db_password}" \
SOCDIS_DB_HOST="${db_host}" \
php -r '
	$out  = "<?php\n";
	$out .= "// Written by bin/install-wp-tests.sh; do not edit.\n";
	$defs = array(
		"ABSPATH"               => getenv( "SOCDIS_ABSPATH" ),
		"DB_NAME"               => getenv( "SOCDIS_DB_NAME" ),
		"DB_USER"               => getenv( "SOCDIS_DB_USER" ),
		"DB_PASSWORD"           => getenv( "SOCDIS_DB_PASSWORD" ),
		"DB_HOST"               => getenv( "SOCDIS_DB_HOST" ),
		"DB_CHARSET"            => "utf8",
		"DB_COLLATE"            => "",
		"WP_DEFAULT_THEME"      => "default",
		"WP_DEBUG"              => true,
		"WP_TESTS_DOMAIN"       => "example.org",
		"WP_TESTS_EMAIL"        => "admin@example.org",
		"WP_TESTS_TITLE"        => "Test Blog",
		"WP_PHP_BINARY"         => "php",
		"WPLANG"                => "",
		"AUTH_KEY"              => "socdis tests",
		"SECURE_AUTH_KEY"       => "socdis tests",
		"LOGGED_IN_KEY"         => "socdis tests",
		"NONCE_KEY"             => "socdis tests",
		"AUTH_SALT"             => "socdis tests",
		"SECURE_AUTH_SALT"      => "socdis tests",
		"LOGGED_IN_SALT"        => "socdis tests",
		"NONCE_SALT"            => "socdis tests",
	);
	foreach ( $defs as $name => $value ) {
		$out .= "define( " . var_export( $name, true ) . ", " . var_export( $value, true ) . " );\n";
	}
	$out .= "\$table_prefix = \"wptests_\";\n";
	file_put_contents( $argv[1], $out );
' "${tests_dir}/wp-tests-config.php"

echo "${tests_dir}"
