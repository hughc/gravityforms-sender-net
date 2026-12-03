<?php
/**
 * Live smoke test for the Gravity Forms Sender add-on.
 *
 * Run against the container's wp-cli:
 *
 *   wp-remote pianotree.dev eval-file \
 *     /var/www/vhosts/pianotree.dev/html/wp-content/plugins/gravityforms-sender/bin/smoke.php
 *
 * Optional arguments are positional, because `wp eval-file` defines only $args and
 * rejects unknown --flags:
 *
 *   group=<id>      pick the target group (default: the first group on the account)
 *   cleanup-only    sweep leftovers from an interrupted run and stop
 *
 * It writes to the live Sender account and deletes everything it created:
 *   1. reads the group and field catalogues through the add-on's own client
 *   2. creates one throwaway custom field and checks the derived {{key}} writes
 *   3. subscribes a synthetic subscriber (automations suppressed), reads it back and
 *      diffs every value, and confirms the group membership landed
 *   4. confirms the live API still ignores an unrecognised field key with HTTP 200 —
 *      the reason the add-on verifies writes instead of trusting the response
 *   5. removes the membership, deletes the subscriber (bulk + asynchronous) and waits
 *      for the delete to land, then deletes the field
 *
 * Leftovers from an interrupted run are swept at startup; the `cleanup-only` argument
 * does the sweep and nothing else.
 *
 * The API token is never printed. Exit status is non-zero if any step fails.
 *
 * @package GravityFormsSender
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/gravityforms-sender.php';

/**
 * Emit a line through WP_CLI when present, plain stdout otherwise.
 *
 * @param string $line   Text to print.
 * @param string $level  log|success|warning|error.
 */
function gfsender_smoke_out( $line, $level = 'log' ) {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::log( $line );

		return;
	}

	echo $line, PHP_EOL;
	unset( $level );
}

$failures = array();

/**
 * Read a positional option of the form `name` or `name=value`.
 *
 * wp eval-file does not expose $assoc_args, so this is the only invocation syntax
 * that actually reaches the script.
 *
 * @param string $name    Option name.
 * @param mixed  $default Value when absent.
 *
 * @return mixed true for a bare flag, the string value for name=value, else $default.
 */
function gfsender_smoke_opt( $name, $default = null ) {
	$args = ( isset( $GLOBALS['gfsender_smoke_args'] ) && is_array( $GLOBALS['gfsender_smoke_args'] ) ) ? $GLOBALS['gfsender_smoke_args'] : array();

	foreach ( $args as $arg ) {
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
 * Record the outcome of one check.
 *
 * @param string $label What is being asserted.
 * @param bool   $ok    Did it pass.
 * @param string $detail Extra context for the report.
 */
function gfsender_smoke_check( $label, $ok, $detail = '' ) {
	global $failures;

	if ( $ok ) {
		gfsender_smoke_out( sprintf( '  PASS  %s%s', $label, $detail ? ' — ' . $detail : '' ) );
	} else {
		$failures[] = $label;
		gfsender_smoke_out( sprintf( '  FAIL  %s%s', $label, $detail ? ' — ' . $detail : '' ) );
	}
}

/**
 * Stop the run with a non-zero shell exit status.
 *
 * WP_CLI has no set_exit_status(); error() prints and halts with status 1, which is
 * what a failed smoke run has to do so a calling script sees the failure.
 *
 * @param string $message Why the run stopped.
 */
function gfsender_smoke_bail( $message ) {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::error( $message );
	} else {
		gfsender_smoke_out( 'FAILED: ' . $message );
		exit( 1 );
	}
}

/**
 * Sender deletes subscribers in the background, so confirm removal by polling.
 *
 * @param GFSender_Api $api   Client.
 * @param string       $email Address to watch.
 * @param int          $tries Number of checks, five seconds apart.
 *
 * @return bool True as soon as Sender stops returning the subscriber.
 */
function gfsender_smoke_wait_for_removal( $api, $email, $tries = 6 ) {
	for ( $i = 0; $i < $tries; $i++ ) {
		$still = $api->get_subscriber( $email );

		if ( is_wp_error( $still ) ) {
			return true;
		}

		sleep( 5 );
	}

	return false;
}

/**
 * Remove smoke subscribers left behind by an interrupted run.
 *
 * Only addresses with the smoke prefix are touched — this is a live account.
 *
 * @param GFSender_Api $api Client.
 */
function gfsender_smoke_sweep( $api ) {
	$rows = $api->paginate( '/subscribers' );

	if ( is_wp_error( $rows ) ) {
		gfsender_smoke_out( '        sweep skipped: ' . $rows->get_error_message() );

		return;
	}

	$stale = array();

	foreach ( (array) $rows as $row ) {
		if ( false !== strpos( strtolower( (string) rgar( $row, 'email' ) ), 'gfsender-smoke-' ) ) {
			$stale[] = rgar( $row, 'email' );
		}
	}

	if ( ! $stale ) {
		return;
	}

	$api->delete_subscribers( $stale );
	gfsender_smoke_out( sprintf( '        swept %d leftover smoke subscriber(s)', count( $stale ) ) );
}

$addon = GFSender::get_instance();
$api   = $addon->get_api();

$GLOBALS['gfsender_smoke_args'] = ( isset( $args ) && is_array( $args ) ) ? $args : array();

if ( ! $api->has_token() ) {
	gfsender_smoke_bail( 'No Sender API token is saved in this site (Forms → Settings → Sender).' );
}

gfsender_smoke_out( 'Sender add-on smoke test' );

// Deleting is asynchronous, so an interrupted run can leave a subscriber behind.
gfsender_smoke_sweep( $api );

if ( gfsender_smoke_opt( 'cleanup-only' ) ) {
	gfsender_smoke_out( 'Cleanup only — nothing created.' );

	return;
}

// ---------------------------------------------------------------- 1. catalogues.
$groups = $api->get_groups( true );

if ( is_wp_error( $groups ) ) {
	gfsender_smoke_bail( 'GET /groups: ' . $groups->get_error_message() );
}

gfsender_smoke_check( 'GET /groups', true, count( $groups ) . ' group(s)' );

foreach ( $groups as $group ) {
	gfsender_smoke_out(
		sprintf( '        %-6s %s (%d active)', rgar( $group, 'id' ), rgar( $group, 'title' ), (int) rgar( $group, 'active_subscribers', 0 ) )
	);
}

$fields = $api->get_fields( true );

if ( is_wp_error( $fields ) ) {
	gfsender_smoke_bail( 'GET /fields: ' . $fields->get_error_message() );
}

$custom = $api->get_custom_fields( true );

gfsender_smoke_check( 'GET /fields', true, sprintf( '%d field(s), %d custom', count( $fields ), count( $custom ) ) );

// A group can be named on the command line; otherwise take the first one.
$group_id = '';

foreach ( $groups as $group ) {
	if ( ! empty( $group['id'] ) ) {
		$group_id = $group['id'];
		break;
	}
}

$opt_group = gfsender_smoke_opt( 'group' );

if ( is_string( $opt_group ) && '' !== $opt_group ) {
	$group_id = $opt_group;
}

if ( ! $group_id ) {
	gfsender_smoke_bail( 'No Sender group exists — create one and re-run.' );
}

gfsender_smoke_out( sprintf( '  using group %s (%s)', $group_id, $addon->get_group_title( $group_id ) ) );

// ------------------------------------------------- 2. a throwaway custom field.
$stamp      = gmdate( 'ymdHis' );
$field_title = 'Smoke ' . $stamp;
$field_type  = 'number';
$field_id    = '';

$created_field = $api->create_field( $field_title, $field_type );

if ( is_wp_error( $created_field ) ) {
	gfsender_smoke_check( 'POST /fields (create custom field)', false, $created_field->get_error_message() );
} else {
	$field_id = rgar( rgar( $created_field, 'data' ), 'id' );
	gfsender_smoke_check( 'POST /fields (create custom field)', (bool) $field_id, 'id ' . $field_id );
}

$field_key   = '';
$created_row = (array) rgar( $created_field, 'data' );
$derived     = GFSender_Mapping::derive_key( $field_title );
$field_key   = GFSender_Mapping::field_key( $created_row );

// GET /fields returns the authoritative key as `name`; the derived slug is the fallback,
// so the two must agree or the rule that generated them has drifted.
gfsender_smoke_check(
	'the API\'s field name and the derived {{key}} agree',
	'' !== $field_key && $field_key === $derived,
	'api ' . rgar( $created_row, 'name' ) . ', derived ' . $derived
);

// A key the account has never heard of, for step 4.
$bogus_key = '{{zz_smoke_bogus_' . $stamp . '}}';

// ------------------------------------------------------- 3. write and read back.
$email = sprintf( 'gfsender-smoke-%s@example.com', $stamp );
$value = 40 + ( (int) substr( $stamp, -1 ) );

$payload = array(
	'email'              => $email,
	'firstname'          => 'GFSender',
	'lastname'           => 'Smoke',
	'groups'             => array( (string) $group_id ),
	'trigger_automation' => false,
	'fields'             => array(
		$field_key => (float) $value,
		$bogus_key => 'should be ignored',
	),
);

$created = $api->create_subscriber( $payload );

if ( is_wp_error( $created ) ) {
	gfsender_smoke_check( 'POST /subscribers (upsert)', false, $created->get_error_message() );
	gfsender_smoke_finish( $api, '', $group_id, $field_id );
	return;
}

$subscriber_id = rgar( rgar( $created, 'data' ), 'id' );
gfsender_smoke_check( 'POST /subscribers (upsert)', (bool) $subscriber_id, 'id ' . $subscriber_id );

$read_back = $api->get_subscriber( $email );

if ( is_wp_error( $read_back ) ) {
	gfsender_smoke_check( 'GET /subscribers/{email}', false, $read_back->get_error_message() );
	gfsender_smoke_finish( $api, $email, $group_id, $field_id );
	return;
}

gfsender_smoke_check( 'GET /subscribers/{email}', true, rgar( $read_back, 'email' ) );

$columns = array();
foreach ( (array) rgar( $read_back, 'columns', array() ) as $column ) {
	$columns[ rgar( $column, 'title' ) ] = rgar( $column, 'value' );
}

gfsender_smoke_check(
	'derived {{key}} wrote the custom field',
	isset( $columns[ $field_title ] ) && (float) $columns[ $field_title ] === (float) $value,
	sprintf( 'key %s sent %s, column reads %s', $field_key, var_export( $value, true ), var_export( isset( $columns[ $field_title ] ) ? $columns[ $field_title ] : null, true ) )
);

gfsender_smoke_check(
	'first/last name landed as top-level params',
	'GFSender' === rgar( $read_back, 'firstname' ) && 'Smoke' === rgar( $read_back, 'lastname' )
);

$tags = array();
foreach ( (array) rgar( $read_back, 'subscriber_tags', array() ) as $tag ) {
	$tags[] = (string) rgar( $tag, 'id' );
}

gfsender_smoke_check( 'group membership', in_array( (string) $group_id, $tags, true ), implode( ', ', $tags ) );

// --------------------------------------------- 4. the silent-drop behaviour trap.
gfsender_smoke_check(
	'an unrecognised field key is accepted but ignored (HTTP 200)',
	! isset( $columns[ 'zz_smoke_bogus_' . $stamp ] ) && false === stripos( wp_json_encode( $read_back ), 'should be ignored' ),
	'this is why the add-on reads back instead of trusting the response'
);

// ------------------------------------------------------------- 5. upsert identity.
$again = $api->create_subscriber(
	array_merge(
		$payload,
		array(
			'lastname' => 'Upsert',
			'fields'   => array( $field_key => (float) ( $value + 1 ) ),
		)
	)
);

if ( is_wp_error( $again ) ) {
	gfsender_smoke_check( 'POST /subscribers is an idempotent upsert', false, $again->get_error_message() );
} else {
	$resub_id = rgar( rgar( $again, 'data' ), 'id' );
	$second   = $api->get_subscriber( $email );
	$same     = $resub_id === $subscriber_id
		&& 'Upsert' === rgar( $second, 'lastname' )
		&& rgar( $second, 'created' ) === rgar( $read_back, 'created' );

	gfsender_smoke_check(
		'POST /subscribers is an idempotent upsert',
		$same,
		sprintf( 'id %s → %s, created %s → %s', $subscriber_id, $resub_id, rgar( $read_back, 'created' ), rgar( $second, 'created' ) )
	);
}

gfsender_smoke_finish( $api, $email, $group_id, $field_id );

/**
 * Clean up whatever the run created and print the verdict.
 *
 * @param GFSender_Api $api      Client.
 * @param string       $email    Test subscriber address.
 * @param string       $group_id Group it was added to.
 * @param string       $field_id Throwaway field ID.
 */
function gfsender_smoke_finish( $api = null, $email = '', $group_id = '', $field_id = '' ) {
	global $failures;

	if ( $api ) {
		if ( $group_id && $email ) {
			$removed = $api->remove_from_group( $group_id, array( $email ) );
			gfsender_smoke_check( 'DELETE /subscribers/groups/{id} (needs a JSON body)', ! is_wp_error( $removed ), is_wp_error( $removed ) ? $removed->get_error_message() : '' );
		}

		if ( $email ) {
			// No DELETE /subscribers/{id} route: deletion is bulk, body-driven and asynchronous.
			$gone = $api->delete_subscribers( array( $email ) );

			gfsender_smoke_check(
				'DELETE /subscribers (bulk, JSON body)',
				! is_wp_error( $gone ),
				is_wp_error( $gone ) ? $gone->get_error_message() : trim( (string) rgar( $gone, 'message' ) )
			);

			if ( ! is_wp_error( $gone ) ) {
				$cleared = gfsender_smoke_wait_for_removal( $api, $email );

				gfsender_smoke_check(
					'test subscriber is really gone (async delete)',
					$cleared,
					$cleared ? '' : 'still listed after 30s — re-run with cleanup-only to sweep it'
				);
			}
		}

		if ( $field_id ) {
			$field_gone = $api->delete_field( $field_id );
			gfsender_smoke_check( 'DELETE /fields/{id}', ! is_wp_error( $field_gone ), is_wp_error( $field_gone ) ? $field_gone->get_error_message() : '' );
		}

		// Nothing of this run may outlive it.
		GFSender_Api::clear_cache();
	}

	if ( $failures ) {
		gfsender_smoke_out( sprintf( 'FAILED (%d): %s', count( $failures ), implode( '; ', $failures ) ) );
		gfsender_smoke_bail( sprintf( '%d check(s) failed.', count( $failures ) ) );
	}

	gfsender_smoke_out( 'ALL CHECKS PASSED — test data removed from Sender.' );
}
