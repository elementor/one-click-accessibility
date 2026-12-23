<?php

namespace EA11y\Modules\Analytics\Rest;

use EA11y\Classes\Logger;
use EA11y\Modules\Analytics\Classes\Route_Base;
use EA11y\Modules\Analytics\Database\Analytics_Entry;
use EA11y\Modules\Analytics\Database\Analytics_Table;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class Events extends Route_Base {
	protected $auth = false;
	public string $path = 'events';

	/**
	 * Maximum accepted raw JSON body size in bytes.
	 */
	private const MAX_BODY_BYTES = 16384;

	/**
	 * Maximum number of events accepted in a single request.
	 */
	private const MAX_EVENTS_PER_REQUEST = 25;

	/**
	 * Maximum requests allowed per rate-limit window.
	 */
	private const RATE_LIMIT_REQUESTS = 20;

	/**
	 * Rate-limit window length in seconds.
	 */
	private const RATE_LIMIT_WINDOW = 60;

	public function get_methods(): array {
		return [ 'POST' ];
	}

	public function get_name(): string {
		return 'events';
	}

	/**
	 * Rate-limit unauthenticated analytics posts by IP + user-agent.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return bool|WP_Error
	 */
	public function post_permission_callback( WP_REST_Request $request ) {
		if ( $this->auth && ! $this->get_permission_callback( $request ) ) {
			return false;
		}

		if ( $this->is_rate_limited() ) {
			return new WP_Error(
				'ea11y_analytics_rate_limited',
				esc_html__( 'Too many analytics requests. Please try again later.', 'pojo-accessibility' ),
				[ 'status' => 429 ]
			);
		}

		return true;
	}

	/**
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function POST( WP_REST_Request $request ) {
		try {
			$raw_data = $request->get_body();

			if ( strlen( $raw_data ) > self::MAX_BODY_BYTES ) {
				return new WP_Error(
					'ea11y_analytics_payload_too_large',
					esc_html__( 'Analytics payload exceeds the maximum allowed size.', 'pojo-accessibility' ),
					[ 'status' => 413 ]
				);
			}

			$events = json_decode( $raw_data, true );

			if ( ! is_array( $events ) ) {
				return new WP_Error(
					'ea11y_analytics_invalid_payload',
					esc_html__( 'Invalid analytics payload.', 'pojo-accessibility' ),
					[ 'status' => 400 ]
				);
			}

			if ( count( $events ) > self::MAX_EVENTS_PER_REQUEST ) {
				return new WP_Error(
					'ea11y_analytics_too_many_events',
					esc_html__( 'Too many analytics events in a single request.', 'pojo-accessibility' ),
					[ 'status' => 413 ]
				);
			}

			foreach ( $events as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['event'] ) || ! is_string( $item['event'] ) ) {
					continue;
				}

				if ( Analytics_Entry::validate_item( $item['event'] ) ) {
					$value = array_key_exists( 'value', $item ) ? sanitize_text_field( $item['value'] ) : null;
					$analytics_entry = new Analytics_Entry([
						'data' => [
							Analytics_Table::EVENT => $item['event'],
							Analytics_Table::VALUE => $value,
						],
					]);
					$analytics_entry->create();
				}
			}
		} catch ( Throwable $t ) {
			Logger::info( $t->getMessage() );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * @return bool True when the caller has exceeded the allowed request rate.
	 */
	private function is_rate_limited(): bool {
		$key = 'ea11y_analytics_rl_' . md5( $this->get_client_ip() . '|' . $this->get_client_user_agent() );
		$count = (int) get_transient( $key );

		if ( $count >= self::RATE_LIMIT_REQUESTS ) {
			return true;
		}

		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );

		return false;
	}

	/**
	 * @return string
	 */
	private function get_client_ip(): string {
		if ( function_exists( 'rest_get_ip_address' ) ) {
			$ip = rest_get_ip_address();
			if ( is_string( $ip ) && '' !== $ip ) {
				return $ip;
			}
		}

		return isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
	}

	/**
	 * @return string
	 */
	private function get_client_user_agent(): string {
		return ! empty( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: 'Unknown';
	}
}
