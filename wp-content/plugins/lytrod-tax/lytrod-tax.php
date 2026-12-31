<?php
/**
 * Plugin Name: Lytrod California Sales Tax
 * Plugin URI:  https://lytrod.com
 * Description: Charges California sales tax on paid checkouts and renewals, using the state's own rate for each billing address.
 * Version:     1.0.0
 * Author:      Lytrod Software
 * Text Domain: lytrod-tax
 * Requires Plugins: woocommerce, woocommerce-subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LTAX_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-rules.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-rates.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-settings.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-calculator.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-renewals.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-checkout.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-order-pay.php';
require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-admin.php';

/*
 * Declare where this plugin stands on High-Performance Order Storage. Without this WooCommerce
 * lists the plugin as "unknown" on the features screen and warns against enabling HPOS.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Subscriptions' ) ) {
			return;
		}

		LTAX_Settings::init();
		LTAX_Calculator::init();
		LTAX_Renewals::init();
		LTAX_Checkout::init();
		LTAX_Order_Pay::init();
		LTAX_Admin::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-notices.php';
			require_once LTAX_PLUGIN_DIR . 'includes/class-ltax-cli.php';
			WP_CLI::add_command( 'lytrod-tax', 'LTAX_CLI' );
		}
	}
);
