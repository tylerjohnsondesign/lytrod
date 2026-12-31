<?php
/**
 * The slice of WordPress that LTAX_Rates needs, so its decisions can be tested without one.
 *
 * Only what the class actually calls. Options and transients live in arrays, and replies from the
 * state's service are queued by the test rather than fetched.
 *
 * @package lytrod-tax
 */

if ( PHP_SAPI !== 'cli' || ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS );
define( 'DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS );

class WP_Error {

	public $message;

	public function __construct( $code = '', $message = '' ) {
		$this->message = $message;
	}

	public function get_error_message() {
		return $this->message;
	}
}

class WP_Stub {

	/** @var array */
	public static $options = array();

	/** @var array name => array( value, expires ) */
	public static $transients = array();

	/** @var array Replies wp_remote_get() hands back, in order. The last one repeats. */
	public static $replies = array();

	/** @var int Requests wp_remote_get() has been asked to make. */
	public static $requests = 0;

	/** @var string[] Warnings logged. */
	public static $log = array();

	public static function reset() {
		self::$options    = array();
		self::$transients = array();
		self::$replies    = array();
		self::$requests   = 0;
		self::$log        = array();
	}

	/** A reply the state's service might send. */
	public static function reply( $code, $body ) {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
		);
	}

	/** When a transient is set to expire, or 0 if it is not set. */
	public static function expiry( $name ) {
		return isset( self::$transients[ $name ] ) ? self::$transients[ $name ]['expires'] : 0;
	}
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, WP_Stub::$options ) ? WP_Stub::$options[ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	WP_Stub::$options[ $name ] = $value;

	return true;
}

function add_option( $name, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $name, WP_Stub::$options ) ) {
		return false;
	}

	WP_Stub::$options[ $name ] = $value;

	return true;
}

function delete_option( $name ) {
	unset( WP_Stub::$options[ $name ] );

	return true;
}

function get_transient( $name ) {
	if ( ! isset( WP_Stub::$transients[ $name ] ) ) {
		return false;
	}

	if ( WP_Stub::$transients[ $name ]['expires'] <= time() ) {
		unset( WP_Stub::$transients[ $name ] );

		return false;
	}

	return WP_Stub::$transients[ $name ]['value'];
}

function set_transient( $name, $value, $ttl = 0 ) {
	WP_Stub::$transients[ $name ] = array(
		'value'   => $value,
		'expires' => time() + (int) $ttl,
	);

	return true;
}

function delete_transient( $name ) {
	unset( WP_Stub::$transients[ $name ] );

	return true;
}

function add_query_arg( $args, $url ) {
	return $url . '?' . http_build_query( $args );
}

function wp_remote_get( $url, $args = array() ) {
	++WP_Stub::$requests;

	if ( ! WP_Stub::$replies ) {
		return new WP_Error( 'none', 'no reply queued' );
	}

	return count( WP_Stub::$replies ) > 1 ? array_shift( WP_Stub::$replies ) : WP_Stub::$replies[0];
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? $response['body'] : '';
}

function wp_cache_delete( $key, $group = '' ) {
	return true;
}

function wp_doing_cron() {
	return false;
}

function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_timezone() {
	return new DateTimeZone( 'America/Los_Angeles' );
}

class WP_Stub_Logger {

	public function warning( $message, $context = array() ) {
		WP_Stub::$log[] = $message;
	}
}

function wc_get_logger() {
	return new WP_Stub_Logger();
}

class WP_Stub_Db {

	public $options = 'wp_options';

	/** Substitutes each %s in turn, so query() and get_col() can read the values back out. */
	public function prepare( $sql, ...$args ) {
		foreach ( $args as $arg ) {
			$sql = preg_replace( '/%s/', "'" . str_replace( "'", "''", (string) $arg ) . "'", $sql, 1 );
		}

		return $sql;
	}

	/** The compare-and-swap in LTAX_Rates::claim(). Returns rows affected, as WordPress does. */
	public function query( $sql ) {
		if ( ! preg_match( "/SET option_value = '(.*)' WHERE option_name = '(.*)' AND option_value = '(.*)'/", $sql, $m ) ) {
			return 0;
		}

		list( , $to, $name, $from ) = $m;

		if ( ! array_key_exists( $name, WP_Stub::$options ) || (string) WP_Stub::$options[ $name ] !== $from ) {
			return 0;
		}

		WP_Stub::$options[ $name ] = $to;

		return 1;
	}

	/** The LIKE sweep in LTAX_Rates::purge(), including its escaped underscores. */
	public function get_col( $sql ) {
		if ( ! preg_match( "/LIKE '(.*)'/", $sql, $m ) ) {
			return array();
		}

		$pattern = '/^' . str_replace( array( '\\\\_', '%' ), array( '_', '.*' ), preg_quote( $m[1], '/' ) ) . '$/';
		$pattern = str_replace( array( '\\%', '\\.\\*' ), array( '.*', '.*' ), $pattern );

		$found = array();

		foreach ( array_keys( WP_Stub::$options ) as $name ) {
			if ( preg_match( $pattern, $name ) ) {
				$found[] = $name;
			}
		}

		foreach ( array_keys( WP_Stub::$transients ) as $name ) {
			if ( preg_match( $pattern, '_transient_' . $name ) ) {
				$found[] = '_transient_' . $name;
			}
		}

		return $found;
	}
}

$GLOBALS['wpdb'] = new WP_Stub_Db();
