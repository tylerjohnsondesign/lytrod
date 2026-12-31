<?php
/**
 * Server-side proxy for the demonstration-file listings.
 *
 * The listings are built from a third-party spreadsheet API. Its credentials used to travel in
 * `src/demofiles/app.js`, a file served verbatim to every visitor — and the same key pair that
 * reads a dataset is the one that writes to it. This endpoint holds the credentials server-side
 * and returns only the rows, so the browser never sees them.
 *
 * Credentials live in the `lytrod_demofiles_keys` option, not in this file and not in git. Seed it
 * with `wp option set lytrod_demofiles_keys --format=json '{"<dataset>":{"access":"…","secret":"…"}}'`.
 * The option's own keys are the allowlist, so this cannot be used to fetch an arbitrary dataset.
 *
 * @package lytrod
 */

defined( 'ABSPATH' ) || exit;

/**
 * Demonstration-file proxy.
 */
class Lytrod_Demofiles_Proxy {

	/**
	 * Where the credentials live.
	 */
	const OPTION = 'lytrod_demofiles_keys';

	/**
	 * How long a dataset is reused before it is fetched again.
	 */
	const CACHE = 600;

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the REST route.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			'lytrod/v1',
			'/demofiles/(?P<dataset>[A-Za-z0-9]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'fetch' ),
				// The listings are public, and this returns only rows the demo page already shows.
				'permission_callback' => '__return_true',
				'args'                => array(
					'dataset' => array(
						'validate_callback' => static function ( $value ) {
							return (bool) preg_match( '/^[A-Za-z0-9]{1,32}$/', (string) $value );
						},
					),
				),
			)
		);
	}

	/**
	 * Return one dataset's rows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function fetch( $request ) {
		$dataset = (string) $request['dataset'];
		$keys    = get_option( self::OPTION, array() );

		if ( ! is_array( $keys ) || ! isset( $keys[ $dataset ]['access'], $keys[ $dataset ]['secret'] ) ) {
			// Unknown dataset, or the option has not been seeded. Either way, say nothing useful.
			return new WP_Error( 'lytrod_demofiles_unknown', __( 'Unknown dataset.', 'lytrod' ), array( 'status' => 404 ) );
		}

		$cache_key = 'lytrod_demofiles_' . md5( $dataset );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return new WP_REST_Response( $cached, 200 );
		}

		$url = add_query_arg(
			array(
				'accessKey'  => rawurlencode( $keys[ $dataset ]['access'] ),
				'secretKey'  => rawurlencode( $keys[ $dataset ]['secret'] ),
				'dataFormat' => 'column',
				'blank'      => 'False',
			),
			'https://api.apispreadsheets.com/data/' . rawurlencode( $dataset ) . '/'
		);

		$response = wp_remote_get( $url, array( 'timeout' => 8 ) );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'lytrod_demofiles_upstream', __( 'The file list is unavailable.', 'lytrod' ), array( 'status' => 502 ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return new WP_Error( 'lytrod_demofiles_upstream', __( 'The file list is unavailable.', 'lytrod' ), array( 'status' => 502 ) );
		}

		set_transient( $cache_key, $body, self::CACHE );

		return new WP_REST_Response( $body, 200 );
	}
}

Lytrod_Demofiles_Proxy::init();
