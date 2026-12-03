<?php
/**
 * Sender (sender.net) REST API client.
 *
 * Thin wp_http wrapper around the Sender v2 API: bearer auth, JSON in/out,
 * pagination, transient caching of the group/field catalogues and normalisation
 * of Sender's three different error envelopes into a single WP_Error shape.
 *
 * Verified behaviour (see docs/API-NOTES.md) — the published docs differ from the
 * live API in ways that matter here:
 *   - POST /subscribers is an idempotent upsert and adds groups without removing
 *     existing membership.
 *   - Unknown keys inside `fields` are silently ignored (HTTP 200), not rejected.
 *   - There is no DELETE /subscribers/{id}; deletion is the bulk
 *     DELETE /subscribers with an e-mail array, and it is asynchronous.
 *
 * @package GravityFormsSender
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GFSender_Api
 */
class GFSender_Api {

	const BASE_URL = 'https://api.sender.net/v2';

	/**
	 * Hard stop for catalogue pagination so a misbehaving API cannot loop forever.
	 */
	const MAX_PAGES = 25;

	const CACHE_TTL = 600;

	const CACHE_TRANSIENT_GROUPS = 'gfsender_groups';
	const CACHE_TRANSIENT_FIELDS = 'gfsender_fields';

	/**
	 * @var string Decrypted API token.
	 */
	private $token;

	/**
	 * @var int Request timeout in seconds.
	 */
	private $timeout;

	/**
	 * @var array Request args filtered from gform_sender_api_request_args.
	 */
	private $args;

	/**
	 * @param string $token API access token.
	 * @param array  $args  Optional. request_timeout => int.
	 */
	public function __construct( $token = '', $args = array() ) {
		$this->token   = is_string( $token ) ? trim( $token ) : '';
		$this->timeout = isset( $args['request_timeout'] ) ? absint( $args['request_timeout'] ) : 15;

		/**
		 * Filter the transport args used for every Sender request.
		 *
		 * @param array $args wp_remote_request() args.
		 */
		$this->args = (array) apply_filters( 'gform_sender_api_request_args', array( 'timeout' => $this->timeout ) );
	}

	/**
	 * @return bool Whether a token is available.
	 */
	public function has_token() {
		return '' !== $this->token;
	}

	/**
	 * Perform a request against the API.
	 *
	 * @param string     $method   HTTP method.
	 * @param string     $endpoint Path relative to the base URL, e.g. '/subscribers'.
	 * @param array      $body     Optional. JSON payload.
	 * @param array      $query    Optional. Query args.
	 *
	 * @return array|WP_Error Decoded response array on success, WP_Error otherwise.
	 */
	public function request( $method, $endpoint, $body = null, $query = array() ) {
		if ( ! $this->has_token() ) {
			return $this->error( 'no_api_key', __( 'No Sender API key is configured.', 'gravityforms-sender' ) );
		}

		$url = self::BASE_URL . $endpoint;

		if ( ! empty( $query ) ) {
			// add_query_arg() already encodes; rawurlencode() here would double-encode.
			$url = add_query_arg( array_map( 'strval', $query ), $url );
		}

		$request_args = array_merge(
			$this->args,
			array(
				'method'  => strtoupper( $method ),
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
			)
		);

		if ( null !== $body ) {
			$request_args['body'] = wp_json_encode( $body );
		}

		/**
		 * Fires before a Sender API request is dispatched.
		 *
		 * @param string $url          Full request URL.
		 * @param string $method       HTTP method.
		 * @param array  $body         Request payload (never contains credentials).
		 */
		do_action( 'gform_sender_before_request', $url, $request_args['method'], $body );

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			return $this->error(
				'http_error',
				/* translators: %s: WP_Error message from the HTTP layer. */
				sprintf( __( 'Sender request failed: %s', 'gravityforms-sender' ), $response->get_error_message() ),
				array( 'status' => 0 )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$rows = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $rows ) ) {
			return $this->error(
				'invalid_json',
				__( 'Sender returned a response that could not be decoded as JSON.', 'gravityforms-sender' ),
				array( 'status' => $code )
			);
		}

		$failure = self::is_failure( $code, $rows );

		if ( $failure ) {
			$data = array(
				'status' => $code,
				'body'   => $rows,
			);

			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
			if ( '' !== $retry_after ) {
				$data['retry_after'] = $retry_after;
			}

			return $this->error( (string) $code, $failure, $data );
		}

		return $rows;
	}

	/**
	 * Determine whether a decoded response represents a failure.
	 *
	 * Sender signals errors three different ways depending on the endpoint:
	 * a non-2xx status, `success: false`, or a Laravel-style `errors` map.
	 *
	 * @param int   $code HTTP status code.
	 * @param array $rows Decoded body.
	 *
	 * @return string|false Error message, or false when the response is a success.
	 */
	public static function is_failure( $code, $rows ) {
		if ( $code < 200 || $code >= 300 ) {
			return self::describe_error( $code, $rows );
		}

		if ( isset( $rows['success'] ) && false === $rows['success'] ) {
			return self::flatten_message( rgar( $rows, 'message' ) ) ?: __( 'Sender rejected the request.', 'gravityforms-sender' );
		}

		if ( ! empty( $rows['errors'] ) && is_array( $rows['errors'] ) ) {
			return self::flatten_message( $rows['errors'] );
		}

		return false;
	}

	/**
	 * Turn any of Sender's error shapes into a readable single line.
	 *
	 * @param int   $code HTTP status code.
	 * @param array $rows Decoded body.
	 *
	 * @return string
	 */
	public static function describe_error( $code, $rows ) {
		$message = self::flatten_message( rgar( $rows, 'message' ) );

		if ( ! $message && ! empty( $rows['errors'] ) ) {
			$message = self::flatten_message( $rows['errors'] );
		}

		if ( ! $message ) {
			$message = self::status_label( $code );
		}

		if ( 401 === $code ) {
			$message = __( 'Sender rejected the API key (401 Unauthorized).', 'gravityforms-sender' );
		} elseif ( 429 === $code ) {
			$message = sprintf(
				/* translators: %s: error detail from Sender. */
				__( 'Sender rate limit reached (429): %s', 'gravityforms-sender' ),
				$message
			);
		}

		return $message;
	}

	/**
	 * Human label for the status codes Sender actually uses.
	 *
	 * @param int $code HTTP status code.
	 *
	 * @return string
	 */
	public static function status_label( $code ) {
		$labels = array(
			400 => __( 'Bad request (400).', 'gravityforms-sender' ),
			401 => __( 'Unauthorized — check the API key (401).', 'gravityforms-sender' ),
			404 => __( 'Resource not found (404).', 'gravityforms-sender' ),
			422 => __( 'Invalid parameters (422).', 'gravityforms-sender' ),
			429 => __( 'Too many requests (429).', 'gravityforms-sender' ),
		);

		if ( isset( $labels[ $code ] ) ) {
			return $labels[ $code ];
		}

		if ( $code >= 500 ) {
			/* translators: %d: HTTP status code. */
			return sprintf( __( 'Sender server error (%d).', 'gravityforms-sender' ), $code );
		}

		/* translators: %d: HTTP status code. */
		return sprintf( __( 'Sender returned HTTP %d.', 'gravityforms-sender' ), $code );
	}

	/**
	 * Flatten Sender's `message` values, which may be a string, a `{text:…}`
	 * object or a `field => [messages]` map.
	 *
	 * @param mixed $message Raw message value.
	 *
	 * @return string
	 */
	public static function flatten_message( $message ) {
		if ( is_string( $message ) ) {
			return $message;
		}

		if ( ! is_array( $message ) ) {
			return '';
		}

		if ( isset( $message['text'] ) && is_string( $message['text'] ) ) {
			return $message['text'];
		}

		$parts = array();
		foreach ( $message as $key => $value ) {
			$value = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			$parts[] = is_int( $key ) ? $value : $key . ': ' . $value;
		}

		return implode( '; ', $parts );
	}

	/**
	 * Build a consistent error object.
	 *
	 * @param string $code    Error code.
	 * @param string $message Human readable message.
	 * @param mixed  $data    Optional context.
	 *
	 * @return WP_Error
	 */
	public function error( $code, $message, $data = null ) {
		return new WP_Error( 'gfsender_' . $code, $message, $data );
	}

	/**
	 * Walk every page of a paginated endpoint.
	 *
	 * Sender defaults to 10 items per page, so a single request silently
	 * truncates larger accounts.
	 *
	 * @param string $endpoint Path to list.
	 * @param array  $query    Optional extra query args.
	 *
	 * @return array|WP_Error List of rows, or WP_Error.
	 */
	public function paginate( $endpoint, $query = array() ) {
		$rows  = array();
		$page  = 1;
		$query = array_merge( array( 'page' => $page ), $query );

		while ( $page <= self::MAX_PAGES ) {
			$response = $this->request( 'GET', $endpoint, null, $query );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$data = rgar( $response, 'data' );

			if ( is_array( $data ) ) {
				$rows = array_merge( $rows, $data );
			}

			$last_page = (int) rgar( rgar( $response, 'meta' ), 'last_page', 1 );

			if ( $page >= max( 1, $last_page ) ) {
				break;
			}

			$page++;
			$query['page'] = $page;
		}

		return $rows;
	}

	/**
	 * List groups, from cache when available.
	 *
	 * @param bool $force Optional. Bypass the cache and refresh from Sender.
	 *
	 * @return array|WP_Error
	 */
	public function get_groups( $force = false ) {
		return $this->get_catalogue( self::CACHE_TRANSIENT_GROUPS, '/groups', $force );
	}

	/**
	 * List fields (built-in and custom), from cache when available.
	 *
	 * @param bool $force Optional. Bypass the cache and refresh from Sender.
	 *
	 * @return array|WP_Error
	 */
	public function get_fields( $force = false ) {
		return $this->get_catalogue( self::CACHE_TRANSIENT_FIELDS, '/fields', $force );
	}

	/**
	 * Only the custom fields, i.e. those Sender does not mark as default.
	 *
	 * @param bool $force Optional. Bypass the cache.
	 *
	 * @return array|WP_Error
	 */
	public function get_custom_fields( $force = false ) {
		$fields = $this->get_fields( $force );

		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		return array_values(
			array_filter(
				$fields,
				static function ( $field ) {
					return is_array( $field ) && ! rgar( $field, 'default', false ) && rgar( $field, 'id' );
				}
			)
		);
	}

	/**
	 * Cached catalogue loader.
	 *
	 * @param string $transient Cache key.
	 * @param string $endpoint  API path.
	 * @param bool   $force     Bypass the cache.
	 *
	 * @return array|WP_Error
	 */
	private function get_catalogue( $transient, $endpoint, $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( $transient );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$rows = $this->paginate( $endpoint );

		if ( is_wp_error( $rows ) ) {
			// Serve a stale catalogue rather than an empty dropdown when Sender is down.
			$stale = get_transient( $transient );
			return is_array( $stale ) ? $stale : $rows;
		}

		set_transient( $transient, $rows, self::CACHE_TTL );

		return $rows;
	}

	/**
	 * Clear the cached group/field catalogues.
	 */
	public static function clear_cache() {
		delete_transient( self::CACHE_TRANSIENT_GROUPS );
		delete_transient( self::CACHE_TRANSIENT_FIELDS );
	}

	/**
	 * Create or update a subscriber.
	 *
	 * @param array $payload See GFSender_Mapping::build_payload().
	 *
	 * @return array|WP_Error Decoded response containing data.id on success.
	 */
	public function create_subscriber( $payload ) {
		return $this->request( 'POST', '/subscribers', $payload );
	}

	/**
	 * Read a subscriber back, used to confirm that mapped values actually landed.
	 *
	 * @param string $identifier Email address, phone or subscriber ID.
	 *
	 * @return array|WP_Error
	 */
	public function get_subscriber( $identifier ) {
		$response = $this->request( 'GET', '/subscribers/' . rawurlencode( $identifier ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = rgar( $response, 'data' );

		return is_array( $data ) ? $data : $this->error( 'not_found', __( 'Sender did not return the subscriber.', 'gravityforms-sender' ) );
	}

	/**
	 * Delete subscribers by e-mail address.
	 *
	 * There is no DELETE /subscribers/{id} route — the live API answers 404
	 * ROUTE_NOT_FOUND for it, despite what the endpoint list suggests. Deletion is
	 * bulk, takes a JSON body (so it cannot go through wp_remote_delete()) and is
	 * asynchronous: the response only acknowledges the job.
	 *
	 * @param array $emails Subscriber e-mail addresses.
	 *
	 * @return array|WP_Error
	 */
	public function delete_subscribers( $emails ) {
		$emails = array_values( array_filter( array_map( 'strval', (array) $emails ), 'strlen' ) );

		if ( ! $emails ) {
			return $this->error( 'no_subscribers', __( 'No subscriber addresses were given to delete.', 'gravityforms-sender' ) );
		}

		return $this->request( 'DELETE', '/subscribers', array( 'subscribers' => $emails ) );
	}

	/**
	 * @param string $email Subscriber e-mail address.
	 *
	 * @return array|WP_Error
	 */
	public function delete_subscriber( $email ) {
		return $this->delete_subscribers( array( $email ) );
	}

	/**
	 * Create a group. Used by the smoke test to build an isolated target list.
	 *
	 * @param string $title Group name.
	 *
	 * @return array|WP_Error
	 */
	public function create_group( $title ) {
		return $this->request( 'POST', '/groups', array( 'title' => $title ) );
	}

	/**
	 * Create a custom field. Used by the smoke test to exercise field mapping.
	 *
	 * @param string $title Field label.
	 * @param string $type  number|text|datetime.
	 *
	 * @return array|WP_Error
	 */
	public function create_field( $title, $type = 'text' ) {
		return $this->request( 'POST', '/fields', array( 'title' => $title, 'type' => $type ) );
	}

	/**
	 * Delete a custom field.
	 *
	 * @param string $id Field ID.
	 *
	 * @return array|WP_Error
	 */
	public function delete_field( $id ) {
		return $this->request( 'DELETE', '/fields/' . rawurlencode( $id ) );
	}

	/**
	 * Remove a subscriber from a group without deleting the subscriber.
	 *
	 * Sender requires a JSON body on this DELETE, which wp_remote_delete() cannot
	 * send, so it goes through request() like everything else.
	 *
	 * @param string $group_id    Group ID.
	 * @param array  $subscribers Email addresses.
	 *
	 * @return array|WP_Error
	 */
	public function remove_from_group( $group_id, $subscribers ) {
		return $this->request( 'DELETE', '/subscribers/groups/' . rawurlencode( $group_id ), array( 'subscribers' => array_values( $subscribers ) ) );
	}

	/**
	 * Validate the configured credentials and report what the account exposes.
	 *
	 * @return array|WP_Error { groups: int, fields: int, custom_fields: int }.
	 */
	public function test_connection() {
		$groups = $this->get_groups( true );
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}

		$fields = $this->get_fields( true );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		$custom = 0;
		foreach ( $fields as $field ) {
			if ( ! rgar( $field, 'default', false ) && rgar( $field, 'id' ) ) {
				$custom++;
			}
		}

		return array(
			'groups'        => count( $groups ),
			'fields'        => count( $fields ),
			'custom_fields' => $custom,
		);
	}
}
