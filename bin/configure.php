<?php
/**
 * Headless configuration helper for the Gravity Forms Sender add-on.
 *
 * The product feature is the settings screen (Forms → Settings → Sender); this is
 * only a way to seed it from the command line, for the first install and for the
 * smoke test. It never prints the token.
 *
 *   wp eval-file wp-content/plugins/gravityforms-sender/bin/configure.php print
 *
 *   env=<path>  Read SENDER_API_KEY from a KEY=VALUE file. Default: .env.sender in the
 *               site workspace, the directory that holds the docroot — the parent of
 *               ABSPATH, so one level above the WordPress install.
 *   print       Show the current masked configuration and exit.
 *
 * The key file is deliberately not beside the plugin: everything under the docroot is
 * served over HTTP, which a .gitignore entry does nothing about. The add-on never reads
 * this file at runtime — the token lives encrypted in the plugin settings — so it is only
 * a bootstrap convenience and may be deleted once seeded (`print` above proves that).
 *
 * Arguments are positional — `wp eval-file` defines only $args and rejects unknown
 * --flags, so a literal `--env-file=` here is a wp-cli global: it loads the file for
 * wp-cli itself and is never passed to the script.
 */

defined( 'ABSPATH' ) || exit;

$args = ( isset( $args ) && is_array( $args ) ) ? $args : array();

/**
 * Read a positional option of the form `name` or `name=value`.
 *
 * @param string $name    Option name.
 * @param mixed  $default Value when absent.
 *
 * @return mixed true for a bare flag, the string value for name=value, else $default.
 */
function gfsender_configure_opt( $name, $default = null ) {
	foreach ( (array) $GLOBALS['gfsender_configure_args'] as $arg ) {
		$arg = (string) $arg;

		if ( $arg === $name ) {
			return true;
		}

		if ( 0 === strpos( $arg, $name . '=' ) ) {
			return substr( $arg, strlen( $name ) + 1 );
		}
	}

	return $default;
}

/**
 * Emit a line through WP_CLI when present, plain stdout otherwise.
 *
 * @param string $line Text to print.
 */
function gfsender_configure_out( $line ) {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::log( $line );

		return;
	}

	echo $line, PHP_EOL;
}

/**
 * Stop with a non-zero shell exit status (WP_CLI has no set_exit_status()).
 *
 * @param string $message Why configuration failed.
 */
function gfsender_configure_bail( $message ) {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::error( $message );
	} else {
		gfsender_configure_out( 'FAILED: ' . $message );
		exit( 1 );
	}
}

$addon = GFSender::get_instance();

$GLOBALS['gfsender_configure_args'] = $args;

if ( gfsender_configure_opt( 'print' ) ) {
	$stored = $addon->get_stored_settings();

	gfsender_configure_out(
		sprintf(
			'api_key: %s (%d chars, %s)',
			$addon->is_configured() ? 'saved' : 'NOT SET',
			strlen( $addon->get_api_key() ),
			0 === strpos( (string) rgar( $stored, 'api_key' ), GFSender::ENC_PREFIX ) ? 'encrypted at rest' : 'plain at rest'
		)
	);
	gfsender_configure_out( 'request_timeout: ' . (int) rgar( $stored, 'request_timeout', 15 ) );

	return;
}

$env_file = gfsender_configure_opt( 'env', dirname( untrailingslashit( ABSPATH ) ) . '/.env.sender' );

if ( ! is_readable( $env_file ) ) {
	gfsender_configure_bail(
		'Cannot read ' . $env_file . ' — pass env=<path>, or paste the token on the Forms → Settings → Sender screen.'
	);
}

$key = '';

foreach ( (array) file( $env_file, FILE_IGNORE_NEW_LINES ) as $line ) {
	$line = trim( $line );

	if ( 0 === strpos( $line, '#' ) || false === strpos( $line, '=' ) ) {
		continue;
	}

	$name = trim( substr( $line, 0, strpos( $line, '=' ) ) );

	if ( 'SENDER_API_KEY' === $name ) {
		// Quotes are part of the file format, not the token.
		$key = trim( substr( $line, strpos( $line, '=' ) + 1 ), " \t\"'" );
	}
}

if ( '' === $key ) {
	gfsender_configure_bail( 'No SENDER_API_KEY= line in ' . $env_file );
}

$settings               = $addon->get_stored_settings();
$settings['api_key']    = $key;
$settings['source']     = 'bin/configure.php';
$settings['source_time'] = gmdate( 'c' );

$addon->update_plugin_settings( $settings );

$round_trip = $addon->get_api_key();

gfsender_configure_out(
	sprintf(
		'%s — token %s, %d chars, %s',
		$round_trip === $key ? 'saved' : 'MISMATCH',
		$addon->is_configured() ? 'configured' : 'MISSING',
		strlen( $round_trip ),
		$round_trip === $key ? 'round-trips through decrypt' : 'did not round-trip'
	)
);

if ( $round_trip !== $key ) {
	gfsender_configure_bail( 'The saved token did not round-trip through decrypt.' );
}
