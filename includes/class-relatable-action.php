<?php
/**
 * Custom Elementor Form Action Base Class for Relatable CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class Relatable_Elementor_Form_Action extends \ElementorPro\Modules\Forms\Classes\Action_Base {

	// Email hash => Relatable person ID for contacts this site has created or found
	const PERSON_IDS_OPTION = 'relatable_person_ids';
	const MAX_KNOWN_PERSONS = 5000;

	private $api_base_url = 'https://api.relatable.one/api/v1';

	public function get_name() {
		return 'relatable_crm';
	}

	public function get_label() {
		return esc_html__( 'Relatable CRM', 'relatable-elementor' );
	}

	/**
	 * Register Form Controls in Elementor Builder
	 */
	public function register_settings_section( $widget ) {
		$widget->start_controls_section(
			'section_relatable',
			[
				'label'     => esc_html__( 'Relatable CRM Field Mapping', 'relatable-elementor' ),
				'condition' => [
					'submit_actions' => $this->get_name(),
				],
			]
		);

		$widget->add_control(
			'relatable_email_field',
			[
				'label'       => esc_html__( 'Email Field ID', 'relatable-elementor' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'description' => esc_html__( 'Mandatory: Standard Elementor Form Field ID for Email (used to search contacts).', 'relatable-elementor' ),
			]
		);

		$widget->add_control(
			'relatable_first_name_field',
			[
				'label' => esc_html__( 'First Name Field ID', 'relatable-elementor' ),
				'type'  => \Elementor\Controls_Manager::TEXT,
			]
		);

		$widget->add_control(
			'relatable_last_name_field',
			[
				'label' => esc_html__( 'Last Name Field ID', 'relatable-elementor' ),
				'type'  => \Elementor\Controls_Manager::TEXT,
			]
		);

		$widget->add_control(
			'relatable_phone_field',
			[
				'label' => esc_html__( 'Phone Field ID', 'relatable-elementor' ),
				'type'  => \Elementor\Controls_Manager::TEXT,
			]
		);

		$widget->add_control(
			'relatable_location_field',
			[
				'label' => esc_html__( 'Location Field ID', 'relatable-elementor' ),
				'type'  => \Elementor\Controls_Manager::TEXT,
			]
		);

		$widget->add_control(
			'relatable_company_field',
			[
				'label' => esc_html__( 'Company Field ID', 'relatable-elementor' ),
				'type'  => \Elementor\Controls_Manager::TEXT,
			]
		);

		$widget->end_controls_section();
	}

	/**
	 * Execute submission logic upon form submit
	 */
	public function run( $record, $ajax_handler ) {
		$settings = $record->get( 'form_settings' );
		$api_key  = Relatable_Elementor_Integration::get_api_key();

		if ( empty( $api_key ) ) {
			$this->report_failure( $ajax_handler, __( 'API key is not configured.', 'relatable-elementor' ) );
			return;
		}

		$fields = $record->get( 'fields' );

		// Helper function to extract field values by Field ID
		$get_field_val = function( $setting_key ) use ( $settings, $fields ) {
			if ( empty( $settings[ $setting_key ] ) ) {
				return '';
			}
			$field_id = $settings[ $setting_key ];
			if ( ! isset( $fields[ $field_id ]['value'] ) ) {
				return '';
			}
			$raw = $fields[ $field_id ]['value'];
			$str = is_array( $raw ) ? implode( ', ', array_map( 'strval', $raw ) ) : (string) $raw;
			return sanitize_text_field( $str );
		};

		$email = sanitize_email( $get_field_val( 'relatable_email_field' ) );
		if ( empty( $email ) || ! is_email( $email ) ) {
			$this->report_failure( $ajax_handler, __( 'a valid email address is required.', 'relatable-elementor' ) );
			return;
		}

		$first_name = $get_field_val( 'relatable_first_name_field' );
		$last_name  = $get_field_val( 'relatable_last_name_field' );
		$phone      = $get_field_val( 'relatable_phone_field' );
		$location   = $get_field_val( 'relatable_location_field' );
		$company    = $get_field_val( 'relatable_company_field' );

		// 1. Find the existing person by email
		$existing_person_id = $this->find_person_id_by_email( $email, $api_key );

		// 2. Prepare Payload matching Relatable schema
		$payload = [
			'first_name'      => $first_name,
			'last_name'       => $last_name,
			'full_name'       => trim( "{$first_name} {$last_name}" ),
			'location'        => $location,
			'email_addresses' => [
				[
					'name'  => 'Work',
					'value' => $email,
				],
			],
		];

		if ( ! empty( $phone ) ) {
			$payload['phone_numbers'] = [
				[
					'name'  => 'Work',
					'value' => $phone,
				],
			];
		}

		if ( ! empty( $company ) ) {
			$payload['companies'] = [
				[
					'title' => $company,
				],
			];
		}

		// 3. Update the existing contact: PUT /people/{id}/api_update
		$response = null;
		if ( $existing_person_id ) {
			$response = $this->api_request( 'PUT', '/people/' . rawurlencode( $existing_person_id ) . '/api_update', $api_key, $payload );

			// The contact was deleted in Relatable since it was last seen: create it again
			if ( ! is_wp_error( $response ) && 404 === $response['code'] ) {
				$this->forget_person_id( $email );
				$existing_person_id = false;
			} elseif ( ! is_wp_error( $response ) && $this->is_success( $response['code'] ) ) {
				$this->remember_person_id( $email, $existing_person_id );
			}
		}

		// 4. Otherwise create a new contact: POST /people
		if ( ! $existing_person_id ) {
			$response = $this->api_request( 'POST', '/people', $api_key, $payload );

			if ( ! is_wp_error( $response ) && $this->is_success( $response['code'] ) ) {
				$person    = isset( $response['body']['person'] ) ? $response['body']['person'] : $response['body'];
				$person_id = is_array( $person ) && ! empty( $person['id'] ) && is_scalar( $person['id'] ) ? (string) $person['id'] : '';

				if ( '' !== $person_id ) {
					$this->remember_person_id( $email, $person_id );

					// Relatable drops the email from a create when the address is already in use,
					// so attach it with an update.
					if ( ! $this->person_has_email( $person, $email ) ) {
						$response = $this->api_request( 'PUT', '/people/' . rawurlencode( $person_id ) . '/api_update', $api_key, $payload );
					}
				}
			}
		}

		// 5. Surface failures to editors and the error log so lost leads are visible
		if ( is_wp_error( $response ) ) {
			$this->report_failure( $ajax_handler, $response->get_error_message() );
			return;
		}

		if ( ! $this->is_success( $response['code'] ) ) {
			$body   = $response['body'];
			$detail = is_array( $body ) && ! empty( $body['message'] ) && is_string( $body['message'] ) ? sanitize_text_field( $body['message'] ) : '';
			if ( '' === $detail && 422 === $response['code'] && ! $existing_person_id ) {
				// Relatable rejects a create when another contact already has the same name
				$detail = 'a contact with this name may already exist in Relatable';
			}
			$this->report_failure( $ajax_handler, sprintf( 'HTTP %d%s', $response['code'], $detail ? ': ' . $detail : '' ) );
		}
	}

	/**
	 * Log a failed API call. Only logged-in editors also see it in the form response:
	 * add_admin_error_message() marks the whole submission as failed, so for visitors it
	 * would replace the success message and skip the redirect even though the other
	 * actions (e.g., the notification email) succeeded.
	 */
	private function report_failure( $ajax_handler, $detail ) {
		error_log( 'Relatable CRM Integration: contact sync failed. ' . $detail );
		if ( current_user_can( 'edit_posts' ) ) {
			$ajax_handler->add_admin_error_message( 'Relatable CRM API Error: ' . $detail );
		}
	}

	/**
	 * Send a request to the Relatable API.
	 *
	 * @return array|WP_Error [ 'code' => int, 'body' => decoded JSON or null ]
	 */
	private function api_request( $method, $path, $api_key, $payload = null ) {
		$args = [
			'method'  => $method,
			'headers' => [
				'Api-Key'      => trim( sanitize_text_field( (string) $api_key ) ),
				'Content-Type' => 'application/json',
			],
			'timeout' => 15,
		];
		if ( null !== $payload ) {
			$json = wp_json_encode( $payload );
			if ( false === $json ) {
				return new \WP_Error( 'json_encode_error', __( 'Failed to encode Relatable API payload.', 'relatable-elementor' ) );
			}
			$args['body'] = $json;
		}

		$response = wp_remote_request( $this->api_base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return [
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => json_decode( wp_remote_retrieve_body( $response ), true ),
		];
	}

	private function is_success( $code ) {
		return $code >= 200 && $code < 300;
	}

	private function person_has_email( $person, $email ) {
		if ( ! is_array( $person ) || empty( $person['email_addresses'] ) || ! is_array( $person['email_addresses'] ) ) {
			return false;
		}
		foreach ( $person['email_addresses'] as $email_entry ) {
			if ( isset( $email_entry['value'] ) && strtolower( trim( $email_entry['value'] ) ) === strtolower( trim( $email ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Find the Relatable contact for an email address.
	 *
	 * Relatable's search does not return contacts created through the API (they have
	 * the "ghost" status), so contacts this plugin creates are remembered locally by a
	 * hash of the email address. Other contacts are found with the search, and each
	 * match is confirmed against the contact's full record, because search results
	 * do not include email addresses.
	 */
	private function find_person_id_by_email( $email, $api_key ) {
		$known = get_option( self::PERSON_IDS_OPTION, [] );
		$key   = $this->email_key( $email );
		if ( is_array( $known ) && ! empty( $known[ $key ] ) ) {
			return (string) $known[ $key ];
		}

		// Encode explicitly so addresses containing "+" match
		$response = $this->api_request( 'GET', '/people?query=' . rawurlencode( $email ) . '&per_page=10', $api_key );
		if ( is_wp_error( $response ) || 200 !== $response['code'] || ! is_array( $response['body'] ) ) {
			return false;
		}

		$data   = $response['body'];
		$people = isset( $data['people'] ) ? $data['people'] : ( isset( $data[0] ) ? $data : [] );

		foreach ( array_slice( $people, 0, 5 ) as $candidate ) {
			if ( empty( $candidate['id'] ) || ! is_scalar( $candidate['id'] ) ) {
				continue;
			}
			$detail = $this->api_request( 'GET', '/person?id=' . rawurlencode( (string) $candidate['id'] ), $api_key );
			if ( is_wp_error( $detail ) || 200 !== $detail['code'] || ! is_array( $detail['body'] ) ) {
				continue;
			}
			$person = isset( $detail['body']['person'] ) ? $detail['body']['person'] : $detail['body'];
			if ( $this->person_has_email( $person, $email ) ) {
				return (string) $candidate['id'];
			}
		}

		return false;
	}

	private function email_key( $email ) {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	private function remember_person_id( $email, $person_id ) {
		$known = get_option( self::PERSON_IDS_OPTION, [] );
		if ( ! is_array( $known ) ) {
			$known = [];
		}
		$key = $this->email_key( $email );
		if ( isset( $known[ $key ] ) && (string) $known[ $key ] === (string) $person_id ) {
			return;
		}
		unset( $known[ $key ] );
		$known[ $key ] = (string) $person_id;
		if ( count( $known ) > self::MAX_KNOWN_PERSONS ) {
			$known = array_slice( $known, -self::MAX_KNOWN_PERSONS, null, true );
		}
		update_option( self::PERSON_IDS_OPTION, $known, false );
	}

	private function forget_person_id( $email ) {
		$known = get_option( self::PERSON_IDS_OPTION, [] );
		$key   = $this->email_key( $email );
		if ( is_array( $known ) && isset( $known[ $key ] ) ) {
			unset( $known[ $key ] );
			update_option( self::PERSON_IDS_OPTION, $known, false );
		}
	}

	public function on_export( $element ) {
		unset(
			$element['settings']['relatable_email_field'],
			$element['settings']['relatable_first_name_field'],
			$element['settings']['relatable_last_name_field'],
			$element['settings']['relatable_phone_field'],
			$element['settings']['relatable_location_field'],
			$element['settings']['relatable_company_field']
		);
		return $element;
	}
}