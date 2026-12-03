<?php
/**
 * Gravity Forms Sender add-on.
 *
 * Registers Sender (https://www.sender.net/) as a target of Gravity Forms
 * submission events: an API key on the settings subview, one or more feeds per
 * form, each targeting a Sender group with a GF field mapped to every Sender
 * target, and a per-entry delivery record.
 *
 * @package GravityFormsSender
 */

defined( 'ABSPATH' ) || exit;

require_once GFORMS_SENDER_PATH . 'includes/class-gfsender-api.php';
require_once GFORMS_SENDER_PATH . 'includes/class-gfsender-mapping.php';

/**
 * Class GFSender
 */
class GFSender extends GFFeedAddOn {

	/**
	 * Marks an encrypted setting value.
	 */
	const ENC_PREFIX = 'enc::';

	/**
	 * Meta name prefix for per-entry delivery records.
	 */
	const META_PREFIX = 'gfsender_feed_';

	/**
	 * Singleton.
	 *
	 * @var GFSender|null
	 */
	private static $instance = null;

	/**
	 * Result of a feed test, rendered after the feed form.
	 *
	 * @var array|null
	 */
	private $test_result = null;

	/**
	 * @var GFSender_Api|null
	 */
	private $api = null;

	/**
	 * @var string
	 */
	protected $_slug = 'sender';

	/**
	 * @var string
	 */
	protected $_path = 'gravityforms-sender/gravityforms-sender.php';

	/**
	 * @var string
	 */
	protected $_version = GFORMS_SENDER_VERSION;

	/**
	 * @var string
	 */
	protected $_min_gravityforms_version = GFORMS_SENDER_MIN_GF_VERSION;

	/**
	 * @return GFSender
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new GFSender();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * Gravity Forms instantiates the add-on through get_instance(), and the entry
	 * panel callbacks assume one instance, so the constructor claims the singleton.
	 */
	public function __construct() {
		self::$instance = $this;

		$this->_full_path = GFORMS_SENDER_FILE;
		$this->_url       = GFORMS_SENDER_URL;
		$this->_title     = __( 'Gravity Forms Sender Add-On', 'gravityforms-sender' );
		$this->_short_title = __( 'Sender', 'gravityforms-sender' );

		// A form may push to several groups, and the order then matters.
		$this->_supports_feed_ordering = true;

		parent::__construct();
	}

	/**
	 * Hook the entry-detail panel and the admin actions.
	 */
	public function init_admin() {
		parent::init_admin();

		add_action( 'gform_entry_info', array( $this, 'entry_detail_panel' ), 10, 2 );

		// Gravity Forms has no per-screen admin_init hook, so both handlers guard on
		// the current screen themselves.
		add_action( 'admin_init', array( $this, 'maybe_handle_feed_page_actions' ), 20 );
		add_action( 'admin_init', array( $this, 'maybe_handle_resend' ), 20 );
	}

	/**
	 * API client for the configured account.
	 *
	 * @return GFSender_Api
	 */
	public function get_api() {
		if ( null === $this->api ) {
			$settings      = $this->get_plugin_settings();
			$timeout       = (int) rgar( $settings, 'request_timeout', 15 );
			$this->api     = new GFSender_Api( $this->get_api_key(), array( 'request_timeout' => $timeout ? $timeout : 15 ) );
		}

		return $this->api;
	}

	/**
	 * Whether the add-on is configured enough to push.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->get_api_key();
	}

	/**
	 * The decrypted API key, or an empty string.
	 *
	 * @return string
	 */
	public function get_api_key() {
		$settings = $this->get_stored_settings();
		$stored   = (string) rgar( $settings, 'api_key', '' );

		if ( '' === $stored ) {
			return '';
		}

		if ( 0 !== strpos( $stored, self::ENC_PREFIX ) ) {
			// Saved before encryption was introduced, or by a site without openssl.
			return $stored;
		}

		$decrypted = GFCommon::openssl_decrypt( substr( $stored, strlen( self::ENC_PREFIX ) ) );

		return false === $decrypted ? '' : $decrypted;
	}

	/**
	 * Plugin settings exactly as stored in the database, without the masking that
	 * get_plugin_settings() applies for the settings screen.
	 *
	 * @return array
	 */
	public function get_stored_settings() {
		$settings = get_option( 'gravityformsaddon_sender_settings' );
		$settings = $this->get_encryptor()->decrypt( $settings );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Settings for the settings screen: the stored key is never echoed back into
	 * the DOM, so the credential is write-only.
	 *
	 * @return array
	 */
	public function get_plugin_settings() {
		$settings = $this->get_stored_settings();

		$settings['api_key']      = '';
		$settings['api_key_is_set'] = '' !== $this->get_api_key();

		return $settings;
	}

	/**
	 * Persist settings, encrypting a newly typed key and keeping the previous one
	 * when the write-only field is submitted empty.
	 *
	 * @param array $settings Posted settings.
	 */
	public function update_plugin_settings( $settings ) {
		$existing = $this->get_stored_settings();
		$posted   = isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '';

		unset( $settings['api_key_is_set'] );

		if ( '' === $posted ) {
			$settings['api_key'] = rgar( $existing, 'api_key', '' );
		} else {
			$encrypted          = GFCommon::openssl_encrypt( $posted );
			$settings['api_key'] = false === $encrypted ? $posted : self::ENC_PREFIX . $encrypted;
		}

		$settings['request_timeout'] = min( 60, max( 3, (int) rgar( $settings, 'request_timeout', 15 ) ) );

		update_option( 'gravityformsaddon_sender_settings', $this->get_encryptor()->encrypt( $settings ) );

		// The catalogues belong to the previous account if the key changed.
		GFSender_Api::clear_cache();

		$this->set_previous_settings( $settings );
	}

	/**
	 * Config screen: Forms → Settings → Sender.
	 *
	 * @return array
	 */
	public function plugin_settings_fields() {
		$has_key = $this->is_configured();

		return array(
			array(
				'name'  => 'sender_account',
				'label' => __( 'Sender Account', 'gravityforms-sender' ),
				'fields' => array(
					array(
						'name'       => 'api_key',
						'type'       => 'text',
						'input_type' => 'password',
						'label'      => __( 'API Access Token', 'gravityforms-sender' ),
						'class'      => 'large',
						'description' => sprintf(
							/* translators: %1$s and %2$s wrap a link to the Sender API token screen. */
							__( 'Create a token in your Sender account under %1$sSettings → API access tokens%2$s. Stored encrypted in this site\'s database and never displayed again after saving.', 'gravityforms-sender' ),
							'<a href="https://app.sender.net/settings/api" target="_blank" rel="noopener noreferrer">',
							'</a>'
						),
						'placeholder' => $has_key ? __( '•••• saved — leave blank to keep, paste a new token to replace', 'gravityforms-sender' ) : '',
					),
					array(
						'name'        => 'request_timeout',
						'type'        => 'text',
						'label'       => __( 'Request timeout (seconds)', 'gravityforms-sender' ),
						'description' => __( 'Applied to every Sender API call. Default 15.', 'gravityforms-sender' ),
						'class'       => 'small',
						'default_value' => 15,
					),
					array(
						'type' => 'html',
						'name' => 'sender_status',
						'label' => __( 'Status', 'gravityforms-sender' ),
						'html'  => array( $this, 'render_account_status' ),
					),
				),
			),
		);
	}

	/**
	 * Account status block on the config screen.
	 *
	 * @return string
	 */
	public function render_account_status() {
		if ( ! $this->is_configured() ) {
			return '<p class="description">' . esc_html__( 'No API token saved yet. Paste a token and save to load your groups and fields.', 'gravityforms-sender' ) . '</p>';
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '<p class="description gfsender-warn">' . esc_html__( 'A token is saved, but this server has no openssl support so it is stored as plain text in the database.', 'gravityforms-sender' ) . '</p>';
		}

		$result = $this->get_api()->test_connection();

		if ( is_wp_error( $result ) ) {
			return sprintf(
				'<p class="gfsender-error dashicons-before dashicons-no-alt"><strong>%s</strong> %s</p>',
				esc_html__( 'Connection failed:', 'gravityforms-sender' ),
				esc_html( $result->get_error_message() )
			);
		}

		return sprintf(
			'<p class="gfsender-ok dashicons-before dashicons-yes-alt"><strong>%s</strong> %s</p>',
			esc_html__( 'Connected.', 'gravityforms-sender' ),
			esc_html(
				sprintf(
					/* translators: 1: group count, 2: field count, 3: custom field count. */
					_n(
						'%1$d group, %2$d fields (%3$d custom) available on this account.',
						'%1$d groups, %2$d fields (%3$d custom) available on this account.',
						$result['groups'],
						'gravityforms-sender'
					),
					$result['groups'],
					$result['fields'],
					$result['custom_fields']
				)
			)
		);
	}

	/**
	 * Hide the feed creation UI until a token is configured.
	 *
	 * @return bool
	 */
	public function can_create_feed() {
		return $this->is_configured();
	}

	/**
	 * @return string
	 */
	public function configure_addon_message() {
		return sprintf(
			/* translators: %1$s and %2$s wrap the link to the add-on settings. */
			__( 'Enter your Sender API token in %1$sForms → Settings → Sender%2$s to create feeds.', 'gravityforms-sender' ),
			'<a href="' . esc_url( $this->get_plugin_settings_url() ) . '">',
			'</a>'
		);
	}

	/**
	 * Feed edit form: name, target group, the fixed built-in columns, then one row
	 * per custom field defined in the Sender account.
	 *
	 * @return array
	 */
	public function feed_settings_fields() {
		$groups = $this->get_api()->get_groups();
		$fields = $this->get_api()->get_custom_fields();

		$fields_section = array(
			array(
				'name'  => 'feedName',
				'type'  => 'text',
				'label' => __( 'Name', 'gravityforms' ),
				'required' => true,
				'class' => 'medium',
			),
		);

		// Active/inactive is a column on the feed table that the framework sets itself
		// (insert_feed() always creates an active feed, the list toggles it), so it is
		// deliberately not a setting here.

		if ( is_wp_error( $groups ) ) {
			$fields_section[] = array(
				'type'  => 'html',
				'name'  => 'sender_api_error',
				'label' => __( 'Sender connection', 'gravityforms-sender' ),
				'html'  => sprintf(
					'<p class="gfsender-error"><strong>%s</strong> %s</p>',
					esc_html__( 'Sender could not be reached:', 'gravityforms-sender' ),
					esc_html( $groups->get_error_message() )
				),
			);
			$groups = array();
		}

		$choices = array();
		foreach ( $groups as $group ) {
			if ( ! empty( $group['id'] ) ) {
				// The settings framework only understands label/value rows, not a map.
				$choices[] = array(
					'value' => $group['id'],
					'label' => rgar( $group, 'title' ) . ' (' . (int) rgar( $group, 'active_subscribers', 0 ) . ')',
				);
			}
		}

		$fields_section[] = array(
			'name'       => 'group_id',
			'type'       => 'select',
			'label'      => __( 'Target Sender group', 'gravityforms-sender' ),
			'required'   => true,
			'choices'    => $choices,
			'description' => $choices
				? __( 'New subscribers are added to this group. Existing group memberships are never removed.', 'gravityforms-sender' )
				: __( 'No groups were returned for this account.', 'gravityforms-sender' ),
			'show_in_feed_list' => true,
		);

		// ---- built-in columns, hard-wired to top-level request params ----
		foreach ( GFSender_Mapping::builtins() as $target => $definition ) {
			$fields_section[] = array(
				'name'    => GFSender_Mapping::setting_name( $target ),
				'type'    => 'field_select',
				'label'   => $definition['label'],
				'required' => $definition['required'],
				'args'    => array( 'field_types' => $definition['field_types'] ),
				'description' => 'email' === $target
					? __( 'Sent as the Sender email address; the submission is rejected if it is not a valid address.', 'gravityforms-sender' )
					: sprintf(
						/* translators: %s: Sender API parameter name. */
						__( 'Written to Sender\'s built-in column via the %s request parameter.', 'gravityforms-sender' ),
						'<code>' . esc_html( $definition['param'] ) . '</code>'
					),
				'show_in_feed_list' => 'email' === $target,
			);
		}

		$fields_section[] = array(
			'name'        => 'phone_country',
			'type'        => 'text',
			'label'       => __( 'Phone country code', 'gravityforms-sender' ),
			'class'       => 'small',
			'placeholder' => 'AU',
			'description' => __( 'Two-letter country code used to give local-format phone numbers a country code, e.g. AU → +61. Numbers without one are skipped rather than rejected.', 'gravityforms-sender' ),
		);

		// ---- custom fields ----
		if ( $fields && ! is_wp_error( $fields ) ) {
			foreach ( $fields as $field ) {
				$fields_section[] = array(
					'name'  => GFSender_Mapping::custom_setting_name( $field['id'] ),
					'type'  => 'field_select',
					/* translators: 1: field label, 2: Sender field type. */
					'label' => sprintf( __( '%1$s', 'gravityforms-sender' ) . ' <span class="gfsender-type">' . esc_html( rgar( $field, 'type', 'text' ) ) . '</span>', esc_html( rgar( $field, 'title', '' ) ) ),
					'args'  => array( 'field_types' => $this->eligible_field_types( rgar( $field, 'type', 'text' ) ) ),
					'description' => '<code>' . esc_html( GFSender_Mapping::field_key( $field ) ) . '</code>',
				);
			}
		} else if ( ! is_wp_error( $fields ) ) {
			$fields_section[] = array(
				'type'  => 'html',
				'name'  => 'sender_no_custom_fields',
				'label' => __( 'Custom fields', 'gravityforms-sender' ),
				'html'  => '<p class="description">' . esc_html__( 'This Sender account has no custom fields. Create them in Sender first; this screen reloads them automatically.', 'gravityforms-sender' ) . '</p>',
			);
		}

		// ---- behaviour ----
		// Radios, not checkboxes: an unticked GF checkbox posts nothing, which is
		// indistinguishable from never having been set. The "Yes" row is first so the
		// rendered default matches the documented Sender default even before a save.
		$fields_section[] = array(
			'name'          => 'trigger_automation',
			'type'          => 'radio',
			'label'         => __( 'Trigger automations', 'gravityforms-sender' ),
			'default_value' => '1',
			'choices'       => array(
				array(
					'value' => '1',
					'label' => __( 'Yes — let Sender run its automations', 'gravityforms-sender' ),
				),
				array(
					'value' => '0',
					'label' => __( 'No — subscribe silently', 'gravityforms-sender' ),
				),
			),
			'description'   => __( 'Sender defaults this to on.', 'gravityforms-sender' ),
		);

		$fields_section[] = array(
			'name'          => 'verify_after_write',
			'type'          => 'radio',
			'label'         => __( 'Verify the write', 'gravityforms-sender' ),
			'default_value' => '1',
			'choices'       => array(
				array(
					'value' => '1',
					'label' => __( 'Yes — read the subscriber back after each submission', 'gravityforms-sender' ),
				),
				array(
					'value' => '0',
					'label' => __( 'No — trust the API response', 'gravityforms-sender' ),
				),
			),
			'description'   => __( 'Sender answers 200/success even for field keys it ignores, so reading back is the only way to catch a mapping that silently does nothing. Costs one extra API call per submission.', 'gravityforms-sender' ),
		);

		$fields_section[] = array(
			'name'              => 'feed_condition',
			'type'              => 'feed_condition',
			'label'             => __( 'Conditional logic', 'gravityforms-sender' ),
			'checkbox_label'    => __( 'Only send to Sender when', 'gravityforms-sender' ),
			'instructions'      => __( 'Push the submission to Sender only if these rules are met — e.g. a consent checkbox is ticked.', 'gravityforms-sender' ),
			'conditions_sub_label' => false,
			'show_in_feed_list' => false,
		);

		return array(
			array(
				'name'  => 'feed_settings',
				'label' => __( 'Sender Feed Settings', 'gravityforms-sender' ),
				'fields' => $fields_section,
			),
		);
	}

	/**
	 * Which GF field types may feed a Sender column of the given type.
	 *
	 * @param string $type Sender field type.
	 *
	 * @return array
	 */
	private function eligible_field_types( $type ) {
		switch ( $type ) {
			case 'number':
				return array( 'number', 'quantity', 'price', 'text', 'select', 'radio' );
			case 'datetime':
				return array( 'date', 'birthday', 'cancellation_date', 'text' );
			default:
				return array( 'text', 'textarea', 'email', 'name', 'phone', 'website', 'address', 'consent', 'select', 'radio', 'checkbox', 'multiselect', 'post_category', 'post_tags', 'hidden', 'quantity', 'number' );
		}
	}

	/**
	 * Feed list columns.
	 *
	 * @return array
	 */
	public function feed_list_columns() {
		return array(
			'feed_name' => __( 'Name', 'gravityforms' ),
			'group'     => __( 'Sender group', 'gravityforms-sender' ),
			'mappings'  => __( 'Mapped fields', 'gravityforms-sender' ),
			'conditions' => __( 'Conditional logic', 'gravityforms-sender' ),
		);
	}

	/**
	 * Group title for the feed list, resolved from the cached catalogue.
	 *
	 * @param array $item Feed row.
	 *
	 * @return string
	 */
	public function get_column_value_group( $item ) {
		$group_id = rgars( $item, 'meta/group_id' );

		if ( ! $group_id ) {
			return '&mdash;';
		}

		$groups = $this->get_api()->get_groups();

		if ( ! is_wp_error( $groups ) ) {
			foreach ( $groups as $group ) {
				if ( rgar( $group, 'id' ) === $group_id ) {
					return esc_html( rgar( $group, 'title' ) );
				}
			}
		}

		// The group has since been deleted in Sender — say so rather than lie.
		return sprintf(
			'<span class="gfsender-error">%s</span>',
			esc_html__( 'Missing group', 'gravityforms-sender' ) . ' <code>' . esc_html( $group_id ) . '</code>'
		);
	}

	/**
	 * Count of mapped fields for the feed list.
	 *
	 * @param array $item Feed row.
	 *
	 * @return string
	 */
	public function get_column_value_mappings( $item ) {
		$meta    = rgars( $item, 'meta', array() );
		$count   = 0;

		foreach ( array_keys( GFSender_Mapping::builtins() ) as $target ) {
			if ( rgars( $meta, GFSender_Mapping::setting_name( $target ) ) ) {
				$count++;
			}
		}

		foreach ( $meta as $key => $value ) {
			if ( $value && 0 === strpos( (string) $key, 'custom_' ) ) {
				$count++;
			}
		}

		return number_format_i18n( $count );
	}

	/**
	 * Feed name for the feed list — the meta key is feedName, not feed_name, so the
	 * framework's automatic lookup would come up empty.
	 *
	 * @param array $item Feed row.
	 *
	 * @return string
	 */
	public function get_column_value_feed_name( $item ) {
		return esc_html( $this->get_feed_name( $item ) );
	}

	/**
	 * Whether conditional logic gates this feed.
	 *
	 * @param array $item Feed row.
	 *
	 * @return string
	 */
	public function get_column_value_conditions( $item ) {
		if ( rgars( $item, 'meta/feed_condition_conditional_logic' ) ) {
			return '<span class="gfsender-badge gfsender-partial">' . esc_html__( 'Conditional', 'gravityforms-sender' ) . '</span>';
		}

		return '<span class="description">' . esc_html__( 'Every submission', 'gravityforms-sender' ) . '</span>';
	}

	/**
	 * @return string
	 */
	public function feed_settings_title() {
		return __( 'Sender Feed Settings', 'gravityforms-sender' );
	}

	/**
	 * Render the feed form, plus the refresh/test controls and any test report.
	 *
	 * @param array   $form     Form object.
	 * @param int|false $feed_id Feed ID when editing an existing feed.
	 */
	public function feed_edit_page( $form, $feed_id ) {
		parent::feed_edit_page( $form, $feed_id );

		$this->render_feed_tools( $form, $feed_id );
		$this->render_test_result();
	}

	/**
	 * Refresh / Test buttons below the feed form.
	 *
	 * @param array     $form     Form object.
	 * @param int|false $feed_id  Feed ID.
	 */
	private function render_feed_tools( $form, $feed_id ) {
		if ( ! $this->is_configured() ) {
			return;
		}

		// parent::feed_edit_page() closes the settings form before returning, so these
		// actions need a form of their own rather than a form= attribute pointing at it.
		echo '<div class="gfsender-feed-tools">';
		echo '<form method="post">';

		wp_nonce_field( 'gfsender_feed_action', 'gfsender_feed_action_nonce' );
		printf( '<input type="hidden" name="gfsender_form_id" value="%s">', esc_attr( rgar( $form, 'id' ) ) );
		printf( '<input type="hidden" name="gfsender_feed_id" value="%s">', esc_attr( $feed_id ) );

		submit_button( __( 'Refresh groups & fields from Sender', 'gravityforms-sender' ), 'button', 'gfsender_refresh', false );

		if ( $feed_id ) {
			echo ' ';
			submit_button( __( 'Test this feed', 'gravityforms-sender' ), 'button button-secondary', 'gfsender_test', false );
			echo '<p class="description">' . esc_html__( 'Testing writes a throwaway subscriber to the target group, confirms each mapped field landed, then deletes it. It uses the saved feed, so save first if you have just changed a mapping.', 'gravityforms-sender' ) . '</p>';
		}

		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Groups and fields are cached for 10 minutes; refreshing reloads both catalogues from Sender.', 'gravityforms-sender' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Test report table.
	 */
	private function render_test_result() {
		if ( ! $this->test_result ) {
			return;
		}

		$result = $this->test_result;

		echo '<div class="gfsender-test-result">';

		if ( ! empty( $result['error'] ) ) {
			printf(
				'<div class="gform-settings-dialog notice notice-error"><p><strong>%s</strong> %s</p></div>',
				esc_html__( 'Feed test failed:', 'gravityforms-sender' ),
				esc_html( $result['error'] )
			);
			echo '</div>';
			return;
		}

		printf(
			'<div class="notice notice-success inline"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Feed test completed.', 'gravityforms-sender' ),
			esc_html( rgar( $result, 'cleanup', '' ) )
		);

		$rows = rgar( $result, 'rows', array() );

		if ( $rows ) {
			echo '<table class="widefat striped gfsender-test-table"><thead><tr><th>' . esc_html__( 'Sender target', 'gravityforms-sender' ) . '</th><th>' . esc_html__( 'Sent', 'gravityforms-sender' ) . '</th><th>' . esc_html__( 'In Sender', 'gravityforms-sender' ) . '</th><th>' . esc_html__( 'Result', 'gravityforms-sender' ) . '</th></tr></thead><tbody>';

			foreach ( $rows as $row ) {
				$ok = rgar( $row, 'ok' );
				echo '<tr>';
				echo '<td>' . esc_html( rgar( $row, 'label' ) ) . '</td>';
				echo '<td><code>' . esc_html( rgar( $row, 'sent' ) ) . '</code></td>';
				echo '<td><code>' . esc_html( rgar( $row, 'actual' ) ) . '</code></td>';
				printf(
					'<td><span class="gfsender-%1$s">%2$s</span></td>',
					$ok ? 'ok' : 'error',
					esc_html( $ok ? __( 'OK', 'gravityforms-sender' ) : __( 'Not written', 'gravityforms-sender' ) )
				);
				echo '</tr>';
			}

			echo '</tbody></table>';
		}

		foreach ( (array) rgar( $result, 'notes', array() ) as $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Handle the refresh and test buttons on the feed screens.
	 */
	public function maybe_handle_feed_page_actions() {
		if ( ! $this->is_feed_edit_page() && ! $this->is_feed_list_page() ) {
			return;
		}

		if ( ! rgpost( 'gfsender_feed_action_nonce' ) ) {
			return;
		}

		check_admin_referer( 'gfsender_feed_action', 'gfsender_feed_action_nonce' );

		if ( ! current_user_can( 'gravityforms_edit_settings' ) && ! $this->current_user_can_any( $this->_capabilities_form_settings ) ) {
			return;
		}

		if ( rgpost( 'gfsender_refresh' ) ) {
			GFSender_Api::clear_cache();
			GFCommon::add_message( __( 'Sender groups and fields reloaded.', 'gravityforms-sender' ) );
			return;
		}

		if ( rgpost( 'gfsender_test' ) ) {
			$feed_id = absint( rgpost( 'gfsender_feed_id' ) ) ? absint( rgpost( 'gfsender_feed_id' ) ) : (int) $this->get_current_feed_id();
			$feed    = $feed_id ? $this->get_feed( $feed_id ) : array();
			$form    = GFAPI::get_form( absint( rgpost( 'gfsender_form_id' ) ) );

			if ( ! $feed || ! $form ) {
				$this->test_result = array( 'error' => __( 'Save the feed before testing it.', 'gravityforms-sender' ) );
				return;
			}

			$this->test_result = $this->run_feed_test( $feed, $form );
		}
	}

	/**
	 * Push a synthetic subscriber, confirm every mapping landed, then clean up.
	 *
	 * @param array $feed Feed object.
	 * @param array $form Form object.
	 *
	 * @return array
	 */
	public function run_feed_test( $feed, $form ) {
		$api = $this->get_api();
		$fields = $api->get_custom_fields();

		if ( is_wp_error( $fields ) ) {
			return array( 'error' => $fields->get_error_message() );
		}

		$group_id = rgars( $feed, 'meta/group_id' );
		$group    = $this->get_group_title( $group_id );

		if ( ! $group_id ) {
			return array( 'error' => __( 'No target group is selected for this feed.', 'gravityforms-sender' ) );
		}

		$sample = GFSender_Mapping::sample_values( $this->test_email() );

		// Build a fake entry so the normal mapping path is what gets exercised.
		$entry  = $this->build_test_entry( $feed, $form, $sample );
		$build  = GFSender_Mapping::build_request( $feed, $form, $entry, $fields );

		if ( is_wp_error( $build ) ) {
			return array( 'error' => $build->get_error_message() );
		}

		$payload = rgars( $build, 'payload' );
		$payload['email'] = $sample['email'];
		$payload['groups'] = array( (string) $group_id );

		$created = $api->create_subscriber( $payload );

		if ( is_wp_error( $created ) ) {
			return array( 'error' => $created->get_error_message() );
		}

		$subscriber = $api->get_subscriber( $sample['email'] );

		if ( is_wp_error( $subscriber ) ) {
			return array(
				'error' => sprintf(
					/* translators: %s: error detail. */
					__( 'Subscriber was written but could not be read back: %s', 'gravityforms-sender' ),
					$subscriber->get_error_message()
				),
			);
		}

		$expected = rgars( $build, 'expected' );
		$expected['Email'] = $sample['email'];
		$missing_labels    = array();

		foreach ( GFSender_Mapping::diff_expected( $expected, $subscriber ) as $mismatch ) {
			$missing_labels[ $mismatch['label'] ] = $mismatch;
		}

		$rows = array();
		foreach ( (array) $expected as $label => $value ) {
			$mismatch = isset( $missing_labels[ $label ] ) ? $missing_labels[ $label ] : null;
			$rows[]   = array(
				'label'  => $label,
				'sent'   => (string) $value,
				'actual' => $mismatch ? (string) rgar( $mismatch, 'actual' ) : (string) $value,
				'ok'     => ! $mismatch,
			);
		}

		// Group membership check.
		$tags = array();
		foreach ( (array) rgar( $subscriber, 'subscriber_tags', array() ) as $tag ) {
			$tags[] = rgar( $tag, 'id' );
		}

		$rows[] = array(
			/* translators: %s: Sender group name. */
			'label'  => sprintf( __( 'Group: %s', 'gravityforms-sender' ), $group ? $group : $group_id ),
			'sent'   => $group_id,
			'actual' => implode( ', ', $tags ),
			'ok'     => in_array( (string) $group_id, array_map( 'strval', $tags ), true ),
		);

		$deleted = $api->delete_subscriber( $sample['email'] );
		$notes   = array();
		$notes[] = is_wp_error( $deleted )
			? sprintf(
				/* translators: %s: email address. */
				__( 'Could not delete the test subscriber %s — delete it manually in Sender.', 'gravityforms-sender' ),
				$sample['email']
			)
			: sprintf(
				/* translators: %s: email address. */
				__( 'Test subscriber %s queued for deletion.', 'gravityforms-sender' ),
				$sample['email']
			);

		$notes = array_merge( $notes, (array) rgars( $build, 'skipped' ) );

		return array(
			'rows'    => $rows,
			'notes'   => $notes,
			'cleanup' => is_wp_error( $deleted ) ? __( 'Cleanup failed.', 'gravityforms-sender' ) : __( 'Test subscriber removal sent to Sender (deletion is asynchronous).', 'gravityforms-sender' ),
		);
	}

	/**
	 * Address used for feed tests: unique per run so nothing stale is reused.
	 *
	 * @return string
	 */
	private function test_email() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? preg_replace( '/[^a-z0-9.\-]/i', '', $host ) : 'example.com';

		// No colons: they are legal in a local part but Sender's validation dislikes them.
		return sprintf( 'gfsender-test-%s@%s', gmdate( 'YmdHis' ), $host );
	}

	/**
	 * Fabricate an entry that carries the sample values through the mapped GF fields,
	 * so the test exercises the same mapping code as a live submission.
	 *
	 * @param array $feed   Feed object.
	 * @param array $form   Form object.
	 * @param array $sample Built-in target => value.
	 *
	 * @return array
	 */
	private function build_test_entry( $feed, $form, $sample ) {
		$meta   = rgars( $feed, 'meta', array() );
		$entry  = array( 'id' => 0, 'form_id' => rgar( $form, 'id' ) );

		foreach ( array_keys( GFSender_Mapping::builtins() ) as $target ) {
			$input_id = rgars( $meta, GFSender_Mapping::setting_name( $target ) );

			if ( ! $input_id ) {
				continue;
			}

			$entry[ (string) $input_id ] = isset( $sample[ $target ] ) ? $sample[ $target ] : 'gfsender test';
		}

		foreach ( $meta as $key => $value ) {
			if ( ! $value || 0 !== strpos( (string) $key, 'custom_' ) ) {
				continue;
			}

			$entry[ (string) $value ] = 'test ' . substr( (string) $key, 7 );
		}

		return $entry;
	}

	/**
	 * Resolve and cache a group title for notes and the feed list.
	 *
	 * @param string $group_id Group ID.
	 *
	 * @return string
	 */
	public function get_group_title( $group_id ) {
		if ( ! $group_id ) {
			return '';
		}

		$groups = $this->get_api()->get_groups();

		if ( is_wp_error( $groups ) ) {
			return $group_id;
		}

		foreach ( $groups as $group ) {
			if ( rgar( $group, 'id' ) === $group_id ) {
				return rgar( $group, 'title', $group_id );
			}
		}

		return $group_id;
	}

	/**
	 * Send the entry to Sender.
	 *
	 * The returned value drives the built-in per-feed status that GF records against
	 * the entry: WP_Error => failed, true => success.
	 *
	 * @param array $feed  Feed object.
	 * @param array $entry Entry object.
	 * @param array $form  Form object.
	 *
	 * @return true|WP_Error
	 */
	public function process_feed( $feed, $entry, $form ) {
		$feed_id = (int) rgar( $feed, 'id' );
		$entry_id = (int) rgar( $entry, 'id' );
		$form_id  = (int) rgar( $form, 'id' );

		$this->log_debug( __METHOD__ . "(): pushing entry #{$entry_id} to Sender feed #{$feed_id}." );

		$api    = $this->get_api();
		$fields = $api->get_custom_fields();

		if ( is_wp_error( $fields ) ) {
			$this->record( $entry_id, $feed_id, 'error', array( 'message' => $fields->get_error_message() ), $form_id );
			$this->add_note( $entry_id, __( 'Sender feed could not load the account field list: ', 'gravityforms-sender' ) . $fields->get_error_message() );
			return $fields;
		}

		$build = GFSender_Mapping::build_request( $feed, $form, $entry, $fields );

		if ( is_wp_error( $build ) ) {
			$this->log_error( __METHOD__ . '(): ' . $build->get_error_message() );
			$this->record( $entry_id, $feed_id, 'error', array( 'message' => $build->get_error_message() ), $form_id );
			$this->add_note( $entry_id, __( 'Sender feed did not send: ', 'gravityforms-sender' ) . $build->get_error_message() );
			return $build;
		}

		$payload  = rgars( $build, 'payload' );
		$group    = $this->get_group_title( rgar( $payload, 'groups', array() ) ? $payload['groups'][0] : '' );
		$response = $api->create_subscriber( $payload );

		if ( is_wp_error( $response ) ) {
			$this->log_error( __METHOD__ . '(): ' . $response->get_error_message() );
			$this->record( $entry_id, $feed_id, 'error', array( 'message' => $response->get_error_message(), 'group' => $group ), $form_id );
			$this->add_note( $entry_id, __( 'Sender rejected the submission: ', 'gravityforms-sender' ) . $response->get_error_message() );
			return $response;
		}

		$subscriber = rgar( $response, 'data' );
		$subscriber_id = rgar( $subscriber, 'id' );
		$email        = rgar( $payload, 'email' );

		$this->log_debug( __METHOD__ . "(): Sender subscriber {$subscriber_id} for {$email}." );

		$missing = array();

		if ( GFSender_Mapping::flag( (array) rgar( $feed, 'meta', array() ), 'verify_after_write', true ) ) {
			$read_back = $api->get_subscriber( $email );

			if ( is_wp_error( $read_back ) ) {
				$this->log_error( __METHOD__ . '(): verification read failed — ' . $read_back->get_error_message() );
			} else {
				$missing = GFSender_Mapping::diff_expected( rgars( $build, 'expected' ), $read_back );

				foreach ( $missing as $mismatch ) {
					$this->log_error(
						sprintf( 'Sender accepted the write but %s was not stored (sent "%s").', $mismatch['label'], $mismatch['expected'] )
					);
				}
			}
		}

		$this->record(
			$entry_id,
			$feed_id,
			$missing ? 'partial' : 'success',
			array(
				'subscriber_id' => $subscriber_id,
				'email'         => $email,
				'group'         => $group,
				'missing'       => wp_list_pluck( $missing, 'label' ),
				'skipped'       => rgars( $build, 'skipped' ),
			),
			$form_id
		);

		$note = sprintf(
			/* translators: 1: subscriber ID, 2: group title. */
			__( 'Sender: subscriber %1$s added to "%2$s".', 'gravityforms-sender' ),
			$subscriber_id ? $subscriber_id : '(unknown)',
			$group ? $group : __( 'no group', 'gravityforms-sender' )
		);

		if ( $missing ) {
			$note .= ' ' . sprintf(
				/* translators: %s: comma-separated list of Sender field labels. */
				__( 'Not stored in Sender: %s.', 'gravityforms-sender' ),
				implode( ', ', wp_list_pluck( $missing, 'label' ) )
			);
		}

		$skipped = (array) rgars( $build, 'skipped' );
		if ( $skipped ) {
			$note .= ' ' . implode( ' ', $skipped );
		}

		$this->add_note( $entry_id, $note );

		return true;
	}

	/**
	 * Store the delivery record against the entry.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param int    $feed_id  Feed ID.
	 * @param string $status   success|partial|error.
	 * @param array  $data     Detail for the entry screen.
	 * @param int    $form_id  Form ID, for the entry meta lookup.
	 */
	private function record( $entry_id, $feed_id, $status, $data, $form_id = 0 ) {
		$data['status']  = $status;
		$data['time']    = time();
		$data['version'] = GFORMS_SENDER_VERSION;

		gform_update_meta( $entry_id, self::META_PREFIX . $feed_id, $data, $form_id );
	}

	/**
	 * Sender block on the entry detail screen, with a resend for failed pushes.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $entry   Entry object.
	 */
	public function entry_detail_panel( $form_id, $entry ) {
		$entry_id = (int) rgar( $entry, 'id' );
		$feeds    = $this->get_feeds( $form_id );

		if ( ! $feeds ) {
			return;
		}

		echo '<h3>' . esc_html__( 'Sender', 'gravityforms-sender' ) . '</h3>';

		foreach ( $feeds as $feed ) {
			$feed_id = (int) rgar( $feed, 'id' );
			$data    = gform_get_meta( $entry_id, self::META_PREFIX . $feed_id );
			$status  = is_array( $data ) ? rgar( $data, 'status', 'none' ) : 'none';

			echo '<div class="gfsender-entry-row">';
			echo '<strong>' . esc_html( $this->get_feed_name( $feed ) ) . '</strong> ';
			printf( '<span class="gfsender-badge gfsender-%1$s">%1$s</span>', esc_html( $status ) );

			if ( is_array( $data ) ) {
				if ( rgar( $data, 'group' ) ) {
					/* translators: %s: Sender group title. */
					echo ' &middot; ' . esc_html( sprintf( __( 'Group: %s', 'gravityforms-sender' ), rgar( $data, 'group' ) ) );
				}
				if ( rgar( $data, 'subscriber_id' ) ) {
					/* translators: %s: Sender subscriber ID. */
					echo ' &middot; ' . esc_html( sprintf( __( 'ID: %s', 'gravityforms-sender' ), rgar( $data, 'subscriber_id' ) ) );
				}
				if ( rgar( $data, 'time' ) ) {
					echo ' &middot; ' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) rgar( $data, 'time' ) ) );
				}
				if ( rgar( $data, 'message' ) ) {
					echo '<br><span class="description">' . esc_html( rgar( $data, 'message' ) ) . '</span>';
				}
				if ( rgar( $data, 'missing' ) ) {
					echo '<br><span class="description gfsender-error">' . esc_html(
						sprintf(
							/* translators: %s: field labels. */
							__( 'Not stored: %s', 'gravityforms-sender' ),
							implode( ', ', (array) rgar( $data, 'missing' ) )
						)
					) . '</span>';
				}
			}

			if ( 'success' !== $status && current_user_can( 'gravityforms_edit_entries' ) ) {
				// The entry detail screen renders this outside any form, so resend needs
				// a form of its own.
				echo '<br>';
				echo '<form method="post" class="gfsender-resend">';
				wp_nonce_field( 'gfsender_resend', 'gfsender_resend_nonce' );
				printf( '<input type="hidden" name="gfsender_resend" value="%s">', esc_attr( $feed_id ) );
				printf( '<input type="hidden" name="gfsender_entry_id" value="%s">', esc_attr( $entry_id ) );
				printf( '<input type="hidden" name="gfsender_form_id" value="%s">', esc_attr( $form_id ) );
				submit_button( __( 'Send to Sender now', 'gravityforms-sender' ), 'button-link', '', false );
				echo '</form>';
			}

			echo '</div>';
		}
	}

	/**
	 * Resend handler for the entry detail screen.
	 */
	public function maybe_handle_resend() {
		if ( 'gf_entries' !== rgget( 'page' ) ) {
			return;
		}

		if ( ! rgpost( 'gfsender_resend' ) || ! rgpost( 'gfsender_resend_nonce' ) ) {
			return;
		}

		check_admin_referer( 'gfsender_resend', 'gfsender_resend_nonce' );

		if ( ! current_user_can( 'gravityforms_edit_entries' ) ) {
			return;
		}

		$feed_id  = absint( rgpost( 'gfsender_resend' ) );
		$entry_id = absint( rgpost( 'gfsender_entry_id' ) );
		$form_id  = absint( rgpost( 'gfsender_form_id' ) );

		$entry = $entry_id ? GFAPI::get_entry( $entry_id ) : null;

		if ( is_null( $entry ) || is_wp_error( $entry ) ) {
			GFCommon::add_error_message( __( 'The entry could not be loaded for resending.', 'gravityforms-sender' ) );
			return;
		}

		$feed = $this->get_feed( $feed_id );
		$form = $form_id ? GFAPI::get_form( $form_id ) : GFAPI::get_form( rgar( $entry, 'form_id' ) );

		if ( ! $feed || ! $form ) {
			GFCommon::add_error_message( __( 'The Sender feed or form could not be loaded.', 'gravityforms-sender' ) );
			return;
		}

		$result = $this->process_feed( $feed, $entry, $form );

		if ( is_wp_error( $result ) ) {
			GFCommon::add_error_message(
				sprintf( /* translators: %s: error detail. */ __( 'Sender resend failed: %s', 'gravityforms-sender' ), $result->get_error_message() )
			);
		} else {
			GFCommon::add_message( __( 'Entry sent to Sender.', 'gravityforms-sender' ) );
		}
	}

	/**
	 * Delete the add-on's data on uninstall.
	 */
	public function uninstall() {
		GFSender_Api::clear_cache();
		delete_option( 'gravityformsaddon_sender_settings' );

		parent::uninstall();
	}

	/**
	 * Feed duplication is safe here: a second feed just pushes again to another group.
	 *
	 * @param int|array $id Feed ID or object.
	 *
	 * @return bool
	 */
	public function can_duplicate_feed( $id ) {
		return true;
	}

	/**
	 * Inline styles for the add-on's admin chrome.
	 *
	 * @return array
	 */
	public function get_css_selectors() {
		return array();
	}
}
