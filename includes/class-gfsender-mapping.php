<?php
/**
 * Mapping between Gravity Forms fields and Sender subscriber targets.
 *
 * Sender addresses its four built-in columns (Email, First name, Last name, Phone
 * number) with top-level request parameters; those are hard-coded here so a user cannot
 * edit something that is fixed by the API. Custom columns are addressed inside `fields`
 * by a `{{key}}` token which the live API also returns from GET /fields as `name`, so
 * that value is used whenever it is present and the title-derived slug is only a
 * fallback. Rows are keyed internally by the field ID (stable across renames).
 *
 * @package GravityFormsSender
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class GFSender_Mapping
 */
class GFSender_Mapping {

	/**
	 * Built-in Sender columns, addressed as top-level POST /subscribers params.
	 *
	 * @return array
	 */
	public static function builtins() {
		return array(
			'email'     => array(
				'param'       => 'email',
				'label'       => __( 'Email address', 'gravityforms-sender' ),
				'required'    => true,
				'field_types' => array( 'email' ),
				'type'        => 'email',
			),
			'firstname' => array(
				'param'       => 'firstname',
				'label'       => __( 'First name', 'gravityforms-sender' ),
				'required'    => false,
				'field_types' => array( 'name', 'text' ),
				'name_input'  => '.2',
				'type'        => 'text',
			),
			'lastname'  => array(
				'param'       => 'lastname',
				'label'       => __( 'Last name', 'gravityforms-sender' ),
				'required'    => false,
				'field_types' => array( 'name', 'text' ),
				'name_input'  => '.3',
				'type'        => 'text',
			),
			'phone'     => array(
				'param'       => 'phone',
				'label'       => __( 'Phone number', 'gravityforms-sender' ),
				'required'    => false,
				'field_types' => array( 'phone', 'text' ),
				'type'        => 'phone',
			),
		);
	}

	/**
	 * The GF field-select setting name for a built-in target.
	 *
	 * @param string $target Builtin key.
	 *
	 * @return string
	 */
	public static function setting_name( $target ) {
		return $target . '_field';
	}

	/**
	 * The feed-meta setting name holding the GF field for a custom Sender field.
	 *
	 * @param string $field_id Sender field ID.
	 *
	 * @return string
	 */
	public static function custom_setting_name( $field_id ) {
		return 'custom_' . $field_id;
	}

	/**
	 * The write key for a Sender field row.
	 *
	 * GET /fields returns it as `name` — e.g. the field titled "Probe 261202051014"
	 * comes back as `{{probe_261202051014}}`. That is authoritative and survives a
	 * rename, so the derived slug is only used when a row arrives without a name.
	 *
	 * @param array $field Field row from GET /fields.
	 *
	 * @return string
	 */
	public static function field_key( $field ) {
		$name = trim( (string) rgar( $field, 'name' ) );

		if ( '' !== $name && 0 === strpos( $name, '{{' ) && false !== strpos( $name, '}}' ) ) {
			return $name;
		}

		return self::derive_key( (string) rgar( $field, 'title', '' ) );
	}

	/**
	 * Derive Sender's `{{key}}` for a custom field from its title.
	 *
	 * Measured against the live API: lower-cased, transliterated, spaces and
	 * parentheses collapsed to underscores, dots preserved, repeated underscores
	 * collapsed, leading/trailing underscores trimmed.
	 *
	 * @param string $title Sender field title.
	 *
	 * @return string
	 */
	public static function derive_key( $title ) {
		$slug = self::transliterate( $title );
		$slug = strtolower( $slug );
		$slug = preg_replace( '/[^a-z0-9.]/', '_', $slug );
		$slug = (string) preg_replace( '/_+/', '_', $slug );
		$slug = trim( $slug, '_' );

		/**
		 * Filter the derived write key for a Sender custom field.
		 *
		 * Escape hatch for titles where the measured rule does not reproduce
		 * Sender's key. Must return the full `{{…}}` token.
		 *
		 * @param string $key   Derived key.
		 * @param string $title Raw Sender field title.
		 */
		return (string) apply_filters( 'gform_sender_derive_key', '{{' . $slug . '}}', $title );
	}

	/**
	 * Best-effort ASCII transliteration matching Sender's own behaviour.
	 *
	 * @param string $title Field title.
	 *
	 * @return string
	 */
	private static function transliterate( $title ) {
		$map = array(
			'Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ß' => 'ss',
			'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue',
			'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Å' => 'A', 'Æ' => 'AE',
			'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae',
			'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
			'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
			'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
			'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
			'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ø' => 'O',
			'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o',
			'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'ù' => 'u', 'ú' => 'u', 'û' => 'u',
			'Ý' => 'Y', 'ý' => 'y', 'ÿ' => 'y',
			'Ç' => 'C', 'ç' => 'c', 'Ñ' => 'N', 'ñ' => 'n',
			'Š' => 'S', 'š' => 's', 'Ž' => 'Z', 'ž' => 'z',
		);

		$title = strtr( $title, $map );

		if ( function_exists( 'iconv' ) ) {
			// iconv's transliteration is locale-dependent; pin it so a derived key never
			// changes because of whatever locale the request happened to run in.
			$locale = setlocale( LC_ALL, '0' );
			setlocale( LC_ALL, 'C' );

			$converted = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $title );

			setlocale( LC_ALL, $locale );

			if ( false !== $converted && '' !== trim( $converted ) ) {
				$title = $converted;
			}
		}

		// Anything iconv leaves as a quote/apostrophe artefact becomes nothing.
		return (string) preg_replace( '/[\'`]/', '', $title );
	}

	/**
	 * Read a GF field value out of an entry.
	 *
	 * Accepts both field IDs ("5") and input IDs ("3.2"), so a Name field can be
	 * mapped per-input.
	 *
	 * @param array $form     Form object.
	 * @param array $entry    Entry object.
	 * @param mixed $input_id Field or input ID.
	 *
	 * @return string
	 */
	public static function entry_value( $form, $entry, $input_id ) {
		$input_id = (string) $input_id;

		if ( '' === $input_id ) {
			return '';
		}

		$field = GFAPI::get_field( $form, $input_id );

		if ( ! $field ) {
			return isset( $entry[ $input_id ] ) ? (string) $entry[ $input_id ] : '';
		}

		$value = $field->get_value_export( $entry, $input_id, true );

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Resolve the input ID to read for a built-in target.
	 *
	 * When a whole Name field is selected for first/last name, read the matching
	 * input rather than the concatenated full name.
	 *
	 * @param string $target Builtin key.
	 * @param string $chosen Selected GF field/input ID.
	 * @param array  $form   Form object.
	 *
	 * @return string
	 */
	public static function resolve_builtin_input( $target, $chosen, $form ) {
		$chosen = (string) $chosen;

		if ( '' === $chosen || false !== strpos( $chosen, '.' ) ) {
			return $chosen;
		}

		$builtin = rgar( self::builtins(), $target );
		$suffix  = $builtin ? rgar( $builtin, 'name_input' ) : '';

		if ( ! $suffix ) {
			return $chosen;
		}

		$field = GFAPI::get_field( $form, $chosen );

		if ( $field && 'name' === $field->type ) {
			return $chosen . $suffix;
		}

		return $chosen;
	}

	/**
	 * Coerce a submitted value to what Sender expects for the field type.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $type  Sender type: text|number|datetime|email|phone.
	 *
	 * @return mixed Null when the value should be omitted.
	 */
	public static function coerce( $value, $type ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( array_map( 'strval', $value ), 'strlen' ) );
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		switch ( $type ) {
			case 'number':
				$number = (float) preg_replace( '/[^0-9.\-]/', '', $value );

				/**
				 * Filter how a numeric Sender field is coerced.
				 *
				 * @param float  $number Coerced number.
				 * @param string $value  Original value.
				 */
				return (float) apply_filters( 'gform_sender_coerce_number', $number, $value );

			case 'datetime':
				$timestamp = strtotime( $value );

				if ( ! $timestamp ) {
					return null;
				}

				/**
				 * Filter the date format sent for Sender datetime fields.
				 *
				 * @param string $format Date format. Default 'Y-m-d H:i:s'.
				 */
				return gmdate( (string) apply_filters( 'gform_sender_datetime_format', 'Y-m-d H:i:s', $value ), $timestamp );

			case 'phone':
				return self::normalize_phone( $value );

			default:
				return $value;
		}
	}

	/**
	 * Sender requires a country code on phone numbers; return E.164-ish digits.
	 *
	 * @param string $value         Submitted phone value.
	 * @param string $default_country Optional 2-letter country code to prefix.
	 *
	 * @return string Empty string when no usable number is available.
	 */
	public static function normalize_phone( $value, $default_country = '' ) {
		$value = (string) $value;

		// Already international.
		if ( 0 === strpos( ltrim( $value ), '+' ) ) {
			$digits = '+' . preg_replace( '/\D/', '', substr( ltrim( $value ), 1 ) );
		} elseif ( 0 === strpos( ltrim( $value ), '00' ) ) {
			$digits = '+' . substr( preg_replace( '/\D/', '', ltrim( $value ) ), 2 );
		} else {
			$digits = preg_replace( '/\D/', '', $value );

			if ( '' === $digits ) {
				return '';
			}

			$country = strtoupper( preg_replace( '/[^A-Za-z]/', '', $default_country ) );

			if ( 2 !== strlen( $country ) ) {
				// No country configured: leave the number off rather than fail the push.
				return '';
			}

			$calling = self::calling_code( $country );

			if ( ! $calling ) {
				return '';
			}

			// Drop the trunk prefix ("0412345678" -> "412345678"); a single leading zero
			// is the prefix, more than one is not ours to guess at.
			$digits = preg_replace( '/^0+(?=\d)/', '', $digits );
			$digits = '+' . $calling . $digits;
		}

		return preg_match( '/^\+[0-9]{6,15}$/', $digits ) ? $digits : '';
	}

	/**
	 * A deliberately small calling-code table: this site sends Australian numbers,
	 * and anything unmapped is dropped with a log line instead of rejected by Sender.
	 *
	 * @param string $country Two-letter country code.
	 *
	 * @return string
	 */
	public static function calling_code( $country ) {
		$codes = array(
			'AU' => '61',
			'NZ' => '64',
			'GB' => '44',
			'UK' => '44',
			'IE' => '353',
			'US' => '1',
			'CA' => '1',
			'DE' => '49',
			'FR' => '33',
			'NL' => '31',
			'SG' => '65',
			'JP' => '81',
		);

		/**
		 * Filter the country => calling-code table used for phone normalisation.
		 *
		 * @param array $codes Map of two-letter codes to calling codes.
		 */
		$codes = (array) apply_filters( 'gform_sender_calling_codes', $codes );

		return isset( $codes[ strtoupper( $country ) ] ) ? $codes[ strtoupper( $country ) ] : '';
	}

	/**
	 * Read a yes/no feed option.
	 *
	 * A feed created by an older version may not carry the key at all, so an absent
	 * option means the documented Sender default rather than "off".
	 *
	 * @param array  $meta    Feed meta.
	 * @param string $name    Option key.
	 * @param bool   $default Value to use when the option is absent.
	 *
	 * @return bool
	 */
	public static function flag( $meta, $name, $default = false ) {
		$value = rgar( $meta, $name );

		if ( null === $value || '' === $value || false === $value ) {
			return (bool) $default;
		}

		return (bool) (int) $value;
	}

	/**
	 * Build the POST /subscribers payload from a feed, form and entry.
	 *
	 * @param array $feed           Feed object.
	 * @param array $form           Form object.
	 * @param array $entry          Entry object.
	 * @param array $custom_fields  Custom field rows from GET /fields (id, title, type).
	 *
	 * @return array|WP_Error {
	 *     @type array $payload   Request body.
	 *     @type array $expected  Values to confirm after the write, keyed by label.
	 *     @type array $skipped   Mapping notes for the log/entry note.
	 * }
	 */
	public static function build_request( $feed, $form, $entry, $custom_fields = array() ) {
		$meta    = rgar( $feed, 'meta', array() );
		$payload = array();
		$expected = array();
		$skipped  = array();

		// ---- Built-in columns --------------------------------------------
		foreach ( self::builtins() as $target => $definition ) {
			$chosen  = rgars( $meta, self::setting_name( $target ) );
			$input_id = self::resolve_builtin_input( $target, $chosen, $form );

			if ( ! $input_id ) {
				if ( $definition['required'] ) {
					return new WP_Error(
						'gfsender_no_email_field',
						__( 'This Sender feed has no email field mapped.', 'gravityforms-sender' ),
						array( 'status' => 0 )
					);
				}
				continue;
			}

			$value = self::entry_value( $form, $entry, $input_id );

			if ( 'email' === $target ) {
				$value = sanitize_email( $value );

				if ( ! $value || ! is_email( $value ) ) {
					return new WP_Error(
						'gfsender_invalid_email',
						sprintf(
							/* translators: %s: the submitted value that is not an email address. */
							__( 'Sender feed requires a valid email address; got "%s".', 'gravityforms-sender' ),
							$value
						),
						array( 'status' => 0 )
					);
				}

				$payload['email']      = $value;
				$expected['Email']     = $value;
				continue;
			}

			if ( 'phone' === $target ) {
				$value = self::normalize_phone( $value, rgar( $meta, 'phone_country', '' ) );

				if ( '' === $value ) {
					$skipped[] = __( 'Phone: value missing or has no country code, not sent.', 'gravityforms-sender' );
					continue;
				}

				$payload['phone']     = $value;
				$expected['Phone']    = $value;
				continue;
			}

			if ( '' === $value ) {
				continue;
			}

			$payload[ $definition['param'] ] = $value;
			$expected[ $definition['label'] ] = $value;
		}

		// ---- Target group -------------------------------------------------
		$group_id = rgar( $meta, 'group_id' );

		if ( ! $group_id ) {
			return new WP_Error(
				'gfsender_no_group',
				__( 'This Sender feed has no target group selected.', 'gravityforms-sender' ),
				array( 'status' => 0 )
			);
		}

		$payload['groups'] = array( (string) $group_id );

		// ---- Custom fields ------------------------------------------------
		$fields_payload = array();

		foreach ( (array) $custom_fields as $field ) {
			$field_id = rgar( $field, 'id' );
			$chosen   = rgars( $meta, self::custom_setting_name( $field_id ) );

			if ( ! $field_id || ! $chosen ) {
				continue;
			}

			$value = self::coerce( self::entry_value( $form, $entry, $chosen ), rgar( $field, 'type', 'text' ) );

			// coerce() yields '' for a phone number it could not give a country code to,
			// which must not be sent: Sender would blank the column.
			if ( ( null === $value || '' === $value ) && ! self::send_empty_values() ) {
				$skipped[] = sprintf(
					/* translators: %s: Sender field label. */
					__( '%s: empty, not sent.', 'gravityforms-sender' ),
					rgar( $field, 'title' )
				);
				continue;
			}

			$key                  = self::field_key( $field );
			$fields_payload[ $key ] = $value;
			$expected[ rgar( $field, 'title' ) ] = (string) $value;
		}

		if ( $fields_payload ) {
			$payload['fields'] = $fields_payload;
		}

		// ---- Behaviour flags ----------------------------------------------
		// Documented as defaulting to true, so an unset option must not mean "silent".
		$payload['trigger_automation'] = self::flag( $meta, 'trigger_automation', true );

		/**
		 * Filter the finished Sender subscriber payload.
		 *
		 * @param array $payload Request body.
		 * @param array $feed    Feed object.
		 * @param array $form    Form object.
		 * @param array $entry   Entry object.
		 */
		$payload = (array) apply_filters( 'gform_sender_subscriber_payload', $payload, $feed, $form, $entry );

		return array(
			'payload'  => $payload,
			'expected' => $expected,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Whether empty submitted values should overwrite the Sender record.
	 *
	 * @return bool
	 */
	public static function send_empty_values() {
		/**
		 * Filter whether empty field values are sent to Sender (overwriting there).
		 *
		 * @param bool $send Default false: an empty GF value leaves Sender untouched.
		 */
		return (bool) apply_filters( 'gform_sender_send_empty_values', false );
	}

	/**
	 * Compare the read-back subscriber record against what was sent.
	 *
	 * Sender answers 200/success for keys it does not recognise, so a write can be
	 * silently partial. This is the only reliable way to detect a lost mapping.
	 *
	 * @param array $expected    Label => value map from build_request().
	 * @param array $subscriber  Subscriber record from GET /subscribers/{email}.
	 *
	 * @return array List of mismatches: { label, expected, actual }.
	 */
	public static function diff_expected( $expected, $subscriber ) {
		$actual = array();

		foreach ( array( 'Email' => 'email', 'First name' => 'firstname', 'Last name' => 'lastname', 'Phone' => 'phone' ) as $label => $param ) {
			if ( isset( $subscriber[ $param ] ) && '' !== $subscriber[ $param ] ) {
				$actual[ $label ] = (string) $subscriber[ $param ];
			}
		}

		foreach ( (array) rgar( $subscriber, 'columns', array() ) as $column ) {
			$title = rgar( $column, 'title' );
			$value = rgar( $column, 'value' );

			if ( $title && ( null === $value || '' === $value ) ) {
				continue;
			}

			if ( $title ) {
				$actual[ $title ] = is_scalar( $value ) ? trim( (string) $value ) : '';
			}
		}

		$missing = array();

		foreach ( (array) $expected as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}

			$got = isset( $actual[ $label ] ) ? $actual[ $label ] : null;

			if ( null === $got ) {
				$missing[] = array(
					'label'    => $label,
					'expected' => (string) $value,
					'actual'   => '',
				);
				continue;
			}

			// Phone is normalised by Sender, so compare digits only.
			$left  = 'phone' === strtolower( $label ) ? preg_replace( '/\D/', '', $value ) : trim( (string) $value );
			$right = 'phone' === strtolower( $label ) ? preg_replace( '/\D/', '', $got ) : trim( (string) $got );

			if ( 0 !== strcasecmp( $left, $right ) ) {
				$missing[] = array(
					'label'    => $label,
					'expected' => (string) $value,
					'actual'   => $got,
				);
			}
		}

		return $missing;
	}

	/**
	 * Synthetic values for the feed test, so a test never writes real contact data.
	 *
	 * @param string $test_email Address to use for the test subscriber.
	 *
	 * @return array Built-in target => value.
	 */
	public static function sample_values( $test_email ) {
		$stamp = gmdate( 'mdHis' );

		return array(
			'email'     => $test_email,
			'firstname' => 'GFSender',
			'lastname'  => 'Test ' . $stamp,
			'phone'     => '+614' . substr( (string) ( time() % 100000000 + 10000000 ), 0, 8 ),
		);
	}
}
