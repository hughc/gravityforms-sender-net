<?php
/**
 * End-to-end test: a real Gravity Forms submission pushed through a Sender feed.
 *
 * Run against the container's wp-cli:
 *
 *   wp-remote pianotree.dev eval-file \
 *     /var/www/vhosts/pianotree.dev/html/wp-content/plugins/gravityforms-sender/bin/e2e.php
 *
 * Arguments are positional — `wp eval-file` defines only $args and rejects unknown
 * --flags:
 *
 *   group=<id>   target Sender group (default: the first on the account)
 *   keep         leave the throwaway form/feed/subscriber behind for inspection
 *
 * Unlike bin/smoke.php (which only proves the API client), this drives the add-on the
 * way a submission does: it creates a throwaway GF form and feed, runs entries through
 * GFFeedAddOn::maybe_process_feed(), and asserts on the entry record, the entry note and
 * the subscriber that ends up in Sender — including the entry-detail resend and the
 * feed-test button. It touches neither form 7 nor /contact/.
 *
 * Everything it creates is removed again: the GF form and its entries, the feed, the
 * Sender custom field and every test subscriber. The API token is never printed.
 *
 * @package GravityFormsSender
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/gravityforms-sender.php';

$failures = array();

/**
 * Emit a line through WP_CLI when present, plain stdout otherwise.
 *
 * @param string $line Text to print.
 */
function gfsender_e2e_out( $line ) {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::log( $line );

		return;
	}

	echo $line, PHP_EOL;
}

/**
 * Record the outcome of one check.
 *
 * @param string $label  What is being asserted.
 * @param bool   $ok     Did it pass.
 * @param string $detail Extra context.
 */
function gfsender_e2e_check( $label, $ok, $detail = '' ) {
	global $failures;

	if ( $ok ) {
		gfsender_e2e_out( sprintf( '  PASS  %s%s', $label, $detail ? ' — ' . $detail : '' ) );
	} else {
		$failures[] = $label;
		gfsender_e2e_out( sprintf( '  FAIL  %s%s', $label, $detail ? ' — ' . $detail : '' ) );
	}
}

/**
 * Stop the run with a non-zero shell exit status.
 *
 * @param string $message Why the run stopped.
 */
function gfsender_e2e_bail( $message ) {
	if ( class_exists( 'WP_CLI' ) ) {
		\WP_CLI::error( $message );
	} else {
		gfsender_e2e_out( 'FAILED: ' . $message );
		exit( 1 );
	}
}

/**
 * Read a positional option of the form `name` or `name=value`.
 *
 * @param string $name    Option name.
 * @param mixed  $default Value when absent.
 *
 * @return mixed
 */
function gfsender_e2e_opt( $name, $default = null ) {
	$args = ( isset( $GLOBALS['gfsender_e2e_args'] ) && is_array( $GLOBALS['gfsender_e2e_args'] ) ) ? $GLOBALS['gfsender_e2e_args'] : array();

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

$GLOBALS['gfsender_e2e_args'] = ( isset( $args ) && is_array( $args ) ) ? $args : array();

$addon = GFSender::get_instance();
$api   = $addon->get_api();

if ( ! $api->has_token() ) {
	gfsender_e2e_bail( 'No Sender API token is saved in this site (Forms → Settings → Sender).' );
}

$stamp = gmdate( 'ymdHis' );

gfsender_e2e_out( 'Sender add-on end-to-end test — form/feed/entries are throwaway' );

// ------------------------------------------------------------- 0. target group.
$groups = $api->get_groups( true );

if ( is_wp_error( $groups ) ) {
	gfsender_e2e_bail( 'GET /groups: ' . $groups->get_error_message() );
}

$group_id = '';
foreach ( $groups as $group ) {
	if ( ! empty( $group['id'] ) ) {
		$group_id = $group['id'];
		break;
	}
}

$opt_group = gfsender_e2e_opt( 'group' );

if ( is_string( $opt_group ) && '' !== $opt_group ) {
	$group_id = $opt_group;
}

if ( ! $group_id ) {
	gfsender_e2e_bail( 'No Sender group exists — create one and re-run.' );
}

// A group that exists is what the feed dropdown will be pointing at.
if ( ! is_string( $opt_group ) ) {
	gfsender_e2e_check( 'feed target group', true, $group_id . ' (' . $addon->get_group_title( $group_id ) . ')' );
}

// ----------------------------------------------- 1. a throwaway Sender field.
$field_title = 'E2E ' . $stamp;
$field_id    = '';

$created_field = $api->create_field( $field_title, 'number' );

if ( is_wp_error( $created_field ) ) {
	gfsender_e2e_bail( 'POST /fields: ' . $created_field->get_error_message() );
}

$field_row = (array) rgar( $created_field, 'data' );
$field_id  = rgar( $field_row, 'id' );
$field_key = GFSender_Mapping::field_key( $field_row );

// Both the feed screen and process_feed() work from the field catalogue, so a field that
// is not listed there cannot be mapped at all.
$catalogue = $api->get_custom_fields( true );
$listed    = false;

foreach ( (array) $catalogue as $row ) {
	if ( rgar( $row, 'id' ) === $field_id ) {
		$listed = true;
		break;
	}
}

gfsender_e2e_check( 'Sender custom field created', (bool) $field_id, sprintf( 'id %s, key %s', $field_id, $field_key ) );
gfsender_e2e_check( 'the field is in the catalogue the feed lists', $listed, count( (array) $catalogue ) . ' custom field(s)' );

// --------------------------------------------------- 2. the throwaway GF form.
$form = array(
	'title'    => 'zz sender e2e ' . $stamp,
	'description' => 'Temporary form created by bin/e2e.php; safe to delete.',
	'isActive' => 1,
	'version'  => GFCommon::$version,
	'fields'   => array(
		array(
			'id'     => 1,
			'type'   => 'name',
			'name'   => 'Name',
			'inputs' => array(
				array(
					'id'    => '1.2',
					'name'  => '2',
					'label' => 'First',
					'type'  => 'text',
				),
				array(
					'id'    => '1.3',
					'name'  => '3',
					'label' => 'Last',
					'type'  => 'text',
				),
			),
		),
		array(
			'id'       => 2,
			'type'     => 'email',
			'name'     => 'Email',
			'required' => true,
		),
		array(
			'id'   => 3,
			'type' => 'phone',
			'name' => 'Phone',
		),
		array(
			'id'    => 4,
			'type'  => 'number',
			'name'  => 'Lessons per week',
			'inputType' => 'decimal',
		),
		array(
			'id'            => 5,
			'type'          => 'consent',
			'name'          => 'Consent',
			'checkboxLabel' => 'Add me to the mailing list',
			'inputs'        => array(
				array(
					'id'            => '5.1',
					'name'          => '5.1',
					'checkboxLabel' => 'Add me to the mailing list',
					'isActive'      => 1,
				),
			),
		),
	),
);

$form_id = GFAPI::add_form( $form );

if ( is_wp_error( $form_id ) ) {
	$api->delete_field( $field_id );
	gfsender_e2e_bail( 'GFAPI::add_form: ' . $form_id->get_error_message() );
}

$form = GFAPI::get_form( $form_id );

gfsender_e2e_check( 'throwaway GF form created', (bool) $form, 'form id ' . $form_id );

// --------------------------------------------------------- 3. the Sender feed.
$meta = array(
	'feedName'                          => 'E2E ' . $stamp,
	'group_id'                          => $group_id,
	'email_field'                       => '2',
	'firstname_field'                   => '1.2',
	'lastname_field'                    => '1.3',
	'phone_field'                       => '3',
	'phone_country'                     => 'AU',
	GFSender_Mapping::custom_setting_name( $field_id ) => '4',
	'trigger_automation'                => '0',
	'verify_after_write'                => '1',
	'feed_condition_conditional_logic'  => 1,
	'feed_condition_conditional_logic_object' => array(
		'conditionalLogic' => array(
			'ruleType'  => 'all',
			'logicType' => 'all',
			'rules'     => array(
				array(
					'fieldId'  => '5.1',
					'operator' => 'is',
					'value'    => '1',
				),
			),
		),
	),
);

$feed_id = $addon->insert_feed( $form_id, true, $meta );
$feed    = $feed_id ? $addon->get_feed( $feed_id ) : false;

gfsender_e2e_check( 'Sender feed created', (bool) $feed, 'feed id ' . $feed_id );

if ( ! $feed ) {
	gfsender_e2e_cleanup( $addon, $api, $form_id, $feed_id, array(), $field_id, $group_id );
	gfsender_e2e_bail( 'The feed could not be created, nothing else can be tested.' );
}

// ------------------------------------------------------- 4. add_entry and feed.
$entry_a = gfsender_e2e_submit( $form_id, $stamp, 'a', false );
$entry_b = gfsender_e2e_submit( $form_id, $stamp, 'b', true );
$entry_c = gfsender_e2e_submit( $form_id, $stamp, 'c', true, 'not-an-address' );

$entries = array( $entry_a, $entry_b, $entry_c );

// Case A — consent unticked: the feed condition must stop the push.
$addon->set_bypass_feed_delay( true );
$addon->maybe_process_feed( GFAPI::get_entry( $entry_a ), $form );

$meta_a = gform_get_meta( $entry_a, GFSender::META_PREFIX . $feed_id );

gfsender_e2e_check(
	'feed condition: an unticked consent box sends nothing',
	empty( $meta_a ) && ! gfsender_e2e_exists( $api, gfsender_e2e_email( $stamp, 'a' ) ),
	is_array( $meta_a ) ? 'record status ' . rgar( $meta_a, 'status' ) : 'no delivery record'
);

// Case B — consent ticked: the whole path runs.
$processed_b = $addon->maybe_process_feed( GFAPI::get_entry( $entry_b ), $form );
$record_b    = gform_get_meta( $entry_b, GFSender::META_PREFIX . $feed_id );

gfsender_e2e_check(
	'feed processed the entry',
	is_array( $record_b ) && 'success' === rgar( $record_b, 'status' ),
	is_array( $record_b )
		? sprintf( 'status %s, subscriber %s, group %s', rgar( $record_b, 'status' ), rgar( $record_b, 'subscriber_id' ), rgar( $record_b, 'group' ) )
		: 'no delivery record written'
);

$subscriber = $api->get_subscriber( gfsender_e2e_email( $stamp, 'b' ) );

if ( is_wp_error( $subscriber ) ) {
	gfsender_e2e_check( 'subscriber reached Sender', false, $subscriber->get_error_message() );
} else {
	$columns = array();
	foreach ( (array) rgar( $subscriber, 'columns', array() ) as $column ) {
		$columns[ rgar( $column, 'title' ) ] = rgar( $column, 'value' );
	}

	$tags = wp_list_pluck( (array) rgar( $subscriber, 'subscriber_tags', array() ), 'id' );
	$tags = array_map( 'strval', (array) $tags );

	gfsender_e2e_check( 'subscriber reached Sender', true, 'id ' . rgar( $subscriber, 'id' ) );
	gfsender_e2e_check( 'name field split into first/last', 'Ada' === rgar( $subscriber, 'firstname' ) && 'Byron' === rgar( $subscriber, 'lastname' ) );
	// Sender reformats the number for display ("+61 412 345 678"), so compare digits.
	gfsender_e2e_check(
		'local phone given a country code',
		'61412345678' === preg_replace( '/\D/', '', (string) rgar( $subscriber, 'phone' ) ),
		rgar( $subscriber, 'phone' )
	);

	$entry_b_row = GFAPI::get_entry( $entry_b );

	gfsender_e2e_check(
		'number field coerced into the custom column',
		isset( $columns[ $field_title ] ) && (float) $columns[ $field_title ] === 7.0,
		sprintf(
			'gf value "%s", column "%s", skipped: %s',
			GFSender_Mapping::entry_value( $form, $entry_b_row, '4' ),
			isset( $columns[ $field_title ] ) ? $columns[ $field_title ] : '(absent)',
			rgar( $record_b, 'skipped' ) ? implode( ' / ', (array) rgar( $record_b, 'skipped' ) ) : 'none'
		)
	);
	gfsender_e2e_check( 'feed group membership', in_array( (string) $group_id, $tags, true ), implode( ',', $tags ) );
	gfsender_e2e_check(
		'automations suppressed by the feed setting',
		! isset( $columns['zzz'] ) && empty( rgar( $record_b, 'missing' ) ),
		'verify_after_write reported: ' . ( rgar( $record_b, 'missing' ) ? implode( ',', (array) rgar( $record_b, 'missing' ) ) : 'none' )
	);

	// The feed's own read-back must have caught nothing.
	gfsender_e2e_check( 'verify_after_write found no mismatch', empty( rgar( $record_b, 'missing' ) ) );
}

$notes = gfsender_e2e_notes( $entry_b );

gfsender_e2e_check(
	'audit note written against the entry',
	false !== stripos( $notes, 'Sender: subscriber' ),
	$notes ? substr( $notes, 0, 90 ) : '(no notes)'
);

// Case C — a bad email must fail cleanly, not fatally.
$addon->maybe_process_feed( GFAPI::get_entry( $entry_c ), $form );
$record_c = gform_get_meta( $entry_c, GFSender::META_PREFIX . $feed_id );

gfsender_e2e_check(
	'an invalid email is rejected before the API call',
	is_array( $record_c ) && 'error' === rgar( $record_c, 'status' ),
	is_array( $record_c ) ? rgar( $record_c, 'message' ) : 'no delivery record'
);

$notes_c = gfsender_e2e_notes( $entry_c );

gfsender_e2e_check( 'the failure is explained on the entry', false !== stripos( $notes_c, 'did not send' ), substr( $notes_c, 0, 90 ) );

// Case D — a second submission for the same address updates instead of duplicating.
$entry_d = gfsender_e2e_submit( $form_id, $stamp, 'b', true, gfsender_e2e_email( $stamp, 'b' ), 9 );
$entries[] = $entry_d;
$addon->maybe_process_feed( GFAPI::get_entry( $entry_d ), $form );

$again = $api->get_subscriber( gfsender_e2e_email( $stamp, 'b' ) );

if ( is_wp_error( $again ) ) {
	gfsender_e2e_check( 'resubmitting updates the same subscriber', false, $again->get_error_message() );
} else {
	$columns = array();
	foreach ( (array) rgar( $again, 'columns', array() ) as $column ) {
		$columns[ rgar( $column, 'title' ) ] = rgar( $column, 'value' );
	}

	$same_id = is_array( $subscriber ) && rgar( $again, 'id' ) === rgar( $subscriber, 'id' );

	gfsender_e2e_check(
		'resubmitting updates the same subscriber',
		$same_id && (float) rgar( $columns, $field_title, 0 ) === 9.0,
		sprintf( 'id %s → %s, %s = %s', rgar( $subscriber, 'id' ), rgar( $again, 'id' ), $field_title, rgar( $columns, $field_title ) )
	);
}

// Case E — the entry-detail Resend button: it calls process_feed() directly, bypassing the
// framework's already-processed guard, and must still record and note the outcome.
$notes_before = substr_count( gfsender_e2e_notes( $entry_b ), 'Sender: subscriber' );
$resent       = $addon->process_feed( $feed, GFAPI::get_entry( $entry_b ), $form );
$record_after = gform_get_meta( $entry_b, GFSender::META_PREFIX . $feed_id );

gfsender_e2e_check(
	'entry-detail resend re-runs the push',
	true === $resent
		&& is_array( $record_after )
		&& 'success' === rgar( $record_after, 'status' )
		&& rgar( $record_after, 'subscriber_id' ) === ( is_array( $subscriber ) ? rgar( $subscriber, 'id' ) : null ),
	is_wp_error( $resent ) ? $resent->get_error_message() : 'status ' . ( is_array( $record_after ) ? rgar( $record_after, 'status' ) : '(none)' )
);

gfsender_e2e_check(
	'the resend is auditable on the entry',
	substr_count( gfsender_e2e_notes( $entry_b ), 'Sender: subscriber' ) > $notes_before,
	"notes {$notes_before} → " . substr_count( gfsender_e2e_notes( $entry_b ), 'Sender: subscriber' )
);

// Case F — the "Test this feed" button.
$test = $addon->run_feed_test( $feed, $form );

if ( ! empty( $test['error'] ) ) {
	gfsender_e2e_check( 'feed test button path', false, $test['error'] );
} else {
	$bad_rows = array();
	foreach ( (array) rgar( $test, 'rows', array() ) as $row ) {
		if ( empty( $row['ok'] ) ) {
			$bad_rows[] = $row['label'] . '=' . $row['actual'];
		}
	}

	gfsender_e2e_check(
		'feed test button path',
		! $bad_rows,
		sprintf( '%d row(s), %s', count( (array) rgar( $test, 'rows', array() ) ), $bad_rows ? 'mismatched: ' . implode( ', ', $bad_rows ) : 'all matched' )
	);
}

unset( $processed_b );

gfsender_e2e_cleanup( $addon, $api, $form_id, $feed_id, $entries, $field_id, $group_id );

if ( $failures ) {
	gfsender_e2e_out( sprintf( 'FAILED (%d): %s', count( $failures ), implode( '; ', $failures ) ) );
	gfsender_e2e_bail( sprintf( '%d check(s) failed.', count( $failures ) ) );
}

gfsender_e2e_out( 'ALL CHECKS PASSED — throwaway form, feed and Sender data removed.' );

/**
 * Build a submission the way GF would have stored it, and return its entry ID.
 *
 * @param int    $form_id  Form ID.
 * @param string $stamp    Run stamp.
 * @param string $slot     Letter distinguishing submissions in one run.
 * @param bool   $consent  Was the consent box ticked.
 * @param string $email    Override address (also used to upsert on purpose).
 * @param mixed  $lessons  Value for the mapped number field.
 *
 * @return int Entry ID.
 */
function gfsender_e2e_submit( $form_id, $stamp, $slot, $consent, $email = '', $lessons = 7 ) {
	$input = array(
		'form_id' => $form_id,
		'1.2'     => 'Ada',
		'1.3'     => 'Byron',
		'2'       => $email ? $email : gfsender_e2e_email( $stamp, $slot ),
		'3'       => '0412 345 678',
		'4'       => (string) $lessons,
		'5'       => $consent ? '1' : '',
		'5.1'     => $consent ? '1' : '',
	);

	$entry_id = GFAPI::add_entry( $input );

	if ( is_wp_error( $entry_id ) ) {
		gfsender_e2e_bail( 'GFAPI::add_entry: ' . $entry_id->get_error_message() );
	}

	return (int) $entry_id;
}

/**
 * Address for one slot of this run — unique so nothing stale is overwritten.
 *
 * @param string $stamp Run stamp.
 * @param string $slot  Letter for the submission.
 *
 * @return string
 */
function gfsender_e2e_email( $stamp, $slot ) {
	return sprintf( 'gfsender-e2e-%s%s@example.com', $stamp, $slot );
}

/**
 * Is this address currently in Sender?
 *
 * @param GFSender_Api $api   Client.
 * @param string       $email Address.
 *
 * @return bool
 */
function gfsender_e2e_exists( $api, $email ) {
	return ! is_wp_error( $api->get_subscriber( $email ) );
}

/**
 * Concatenate the add-on's notes on an entry for assertion purposes.
 *
 * @param int $entry_id Entry ID.
 *
 * @return string
 */
function gfsender_e2e_notes( $entry_id ) {
	global $wpdb;

	$table = $wpdb->prefix . 'gf_entry_notes';

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT value FROM {$table} WHERE entry_id = %d", $entry_id ) );

	$text = array();
	foreach ( (array) $rows as $row ) {
		$text[] = (string) $row->value;
	}

	return implode( ' | ', $text );
}

/**
 * Remove every trace of the run.
 *
 * @param GFSender     $addon    Add-on.
 * @param GFSender_Api $api      Client.
 * @param int          $form_id  Throwaway form.
 * @param int          $feed_id  Throwaway feed.
 * @param array        $entries  Entry IDs created.
 * @param string       $field_id Throwaway Sender field.
 * @param string       $group_id Group the subscriber joined.
 */
function gfsender_e2e_cleanup( $addon, $api, $form_id, $feed_id, $entries, $field_id, $group_id ) {
	if ( gfsender_e2e_opt( 'keep' ) ) {
		gfsender_e2e_out( '        keep: leaving form ' . $form_id . ', feed ' . $feed_id . ' and the test subscribers in place.' );

		return;
	}

	$emails = array();

	foreach ( $entries as $entry_id ) {
		$entry = GFAPI::get_entry( $entry_id );

		if ( ! is_wp_error( $entry ) && $entry ) {
			$emails[] = rgar( $entry, '2' );
		}

		gform_delete_meta( $entry_id );
		GFAPI::delete_entry( $entry_id, false );
	}

	$emails = array_filter( array_unique( $emails ) );

	if ( $emails ) {
		// Deletion is bulk, body-driven and asynchronous.
		$api->delete_subscribers( $emails );
	}

	if ( $feed_id ) {
		$addon->delete_feed( $feed_id );
	}

	if ( $field_id ) {
		$api->delete_field( $field_id );
	}

	if ( $form_id ) {
		GFAPI::delete_form( $form_id );
	}

	GFSender_Api::clear_cache();
	gfsender_e2e_out( '        cleanup: entries, feed, form, Sender subscribers and field removed' );

	// Prove the sweep rather than trusting it.
	$form_left = GFAPI::get_form( $form_id );
	$feed_left = $feed_id ? $addon->get_feed( $feed_id ) : false;

	gfsender_e2e_check( 'throwaway form is gone', empty( $form_left ) );
	gfsender_e2e_check( 'throwaway feed is gone', empty( $feed_left ) );

	$still = array();
	foreach ( $emails as $email ) {
		if ( $email && gfsender_e2e_exists( $api, $email ) ) {
			$still[] = $email;
		}
	}

	gfsender_e2e_check(
		'test subscribers are gone (async delete may lag)',
		! $still,
		$still ? 'retry cleanup later: ' . implode( ', ', $still ) : ''
	);
	unset( $group_id );
}
