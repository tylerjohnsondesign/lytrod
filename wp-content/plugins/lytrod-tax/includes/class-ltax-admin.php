<?php
/**
 * Shows staff how an order was taxed, and lets them find the ones to check.
 *
 * Built for the posts-based order screens this store uses.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Admin {

	const FILTER = 'ltax_check';

	public static function init() {
		add_action( 'add_meta_boxes_shop_order', array( __CLASS__, 'add_box' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'show_filter' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'apply_filter' ) );

		/*
		 * The same three, for High-Performance Order Storage. It is off on this store, but these
		 * hooks are the only thing keeping the box and the flagged-orders filter working the day
		 * it is switched on -- and nothing would announce their absence.
		 */
		add_action( 'add_meta_boxes_woocommerce_page_wc-orders', array( __CLASS__, 'add_box' ) );
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'show_filter' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'filter_order_query' ) );
	}

	/**
	 * The flagged-orders filter, for the HPOS orders list.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public static function filter_order_query( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		if ( empty( $_GET[ self::FILTER ] ) ) {
			return $args;
		}

		$meta   = isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array();
		$meta[] = array(
			'key'     => '_ltax_flag',
			'compare' => 'EXISTS',
		);

		$args['meta_query'] = array_filter( $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query

		return $args;
	}

	/**
	 * What each flag means to staff.
	 *
	 * @return array
	 */
	private static function flags() {
		return array(
			'no_address'         => __( 'No billing address, so no tax was charged. Ask the customer for one.', 'lytrod-tax' ),
			'incomplete_address' => __( 'Incomplete California address. The statewide base rate was used.', 'lytrod-tax' ),
			'lookup_failed'      => __( 'The state could not match this address, or its service was down. The last known or statewide base rate was used.', 'lytrod-tax' ),
			'several_rates'      => __( 'The address is on a tax boundary. The lowest matching rate was used.', 'lytrod-tax' ),
			'rate_limited'       => __( 'Too many rate lookups came from this visitor at once, so the statewide base rate was used. Check the order before relying on its tax.', 'lytrod-tax' ),
			'stale_rate'         => __( 'The state could not be reached, and the rate on file predates the current quarter. District rates change each quarter, so check this one.', 'lytrod-tax' ),
		);
	}

	public static function add_box() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		/*
		 * Register against whichever screen is actually in use.
		 *
		 * Hardcoding 'shop_order' meant the box simply never appeared once High-Performance Order
		 * Storage was on: that screen renders as 'woocommerce_page_wc-orders', and a box
		 * registered elsewhere is never drawn. wc_get_page_screen_id() returns the right one
		 * either way.
		 */
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box( 'ltax', __( 'California sales tax', 'lytrod-tax' ), array( __CLASS__, 'show_box' ), $screen, 'side' );
	}

	/**
	 * @param WP_Post $post Order post.
	 */
	public static function show_box( $post_or_order ) {
		// Legacy screens hand over a WP_Post, HPOS a WC_Order. wc_get_order() takes either.
		$order = wc_get_order( $post_or_order );
		$rate  = $order ? $order->get_meta( '_ltax_rate' ) : '';
		$flag  = $order ? $order->get_meta( '_ltax_flag' ) : '';

		if ( '' === $rate && '' === $flag ) {
			echo '<p>' . esc_html__( 'No California sales tax on this order.', 'lytrod-tax' ) . '</p>';
			return;
		}

		if ( '' !== $rate ) {
			$sources = array(
				'state'       => __( 'State rate lookup', 'lytrod-tax' ),
				'saved'       => __( 'Last rate found for this address', 'lytrod-tax' ),
				'base'        => __( 'Statewide base rate', 'lytrod-tax' ),
				'cache_stale' => __( 'Rate on file from a previous quarter', 'lytrod-tax' ),
			);
			$source  = $order->get_meta( '_ltax_source' );

			printf(
				'<p><strong>%1$s%%</strong> %2$s<br>%3$s%4$s</p>',
				esc_html( (float) $rate * 100 ),
				esc_html( $order->get_meta( '_ltax_area' ) ),
				esc_html( isset( $sources[ $source ] ) ? $sources[ $source ] : $source ),
				/* translators: %s: California tax area code. */
				$order->get_meta( '_ltax_tac' ) ? '<br>' . esc_html( sprintf( __( 'Area code %s', 'lytrod-tax' ), $order->get_meta( '_ltax_tac' ) ) ) : ''
			);
		}

		if ( '' !== $flag ) {
			$flags = self::flags();
			echo '<p><strong>' . esc_html__( 'Please check:', 'lytrod-tax' ) . '</strong> ' . esc_html( isset( $flags[ $flag ] ) ? $flags[ $flag ] : $flag ) . '</p>';
		}
	}

	/**
	 * @param string $post_type Post type being listed.
	 */
	public static function show_filter( $post_type ) {
		if ( 'shop_order' !== $post_type ) {
			return;
		}

		printf(
			'<select name="%1$s"><option value="">%2$s</option><option value="1"%3$s>%4$s</option></select>',
			esc_attr( self::FILTER ),
			esc_html__( 'All sales tax', 'lytrod-tax' ),
			selected( ! empty( $_GET[ self::FILTER ] ), true, false ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
			esc_html__( 'Sales tax to check', 'lytrod-tax' )
		);
	}

	/**
	 * @param WP_Query $query Query.
	 */
	public static function apply_filter( $query ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		if ( ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) || empty( $_GET[ self::FILTER ] ) ) {
			return;
		}

		$meta   = (array) $query->get( 'meta_query' );
		$meta[] = array(
			'key'     => '_ltax_flag',
			'compare' => 'EXISTS',
		);

		$query->set( 'meta_query', array_filter( $meta ) );
	}
}
