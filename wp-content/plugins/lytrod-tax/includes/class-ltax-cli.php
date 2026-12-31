<?php
/**
 * WP-CLI commands for California sales tax.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `wp lytrod-tax`
 */
class LTAX_CLI {

	/**
	 * Show the rate for an address.
	 *
	 * ## OPTIONS
	 *
	 * <street>
	 * : Street address.
	 *
	 * <city>
	 * : City.
	 *
	 * <zip>
	 * : ZIP code.
	 *
	 * [--state=<state>]
	 * : Two-letter state.
	 * ---
	 * default: CA
	 * ---
	 *
	 * [--country=<country>]
	 * : Two-letter country.
	 * ---
	 * default: US
	 * ---
	 */
	public function rate( $args, $assoc_args ) {
		$address = array(
			'country'  => $assoc_args['country'],
			'state'    => $assoc_args['state'],
			'street'   => $args[0],
			'city'     => $args[1],
			'postcode' => $args[2],
		);

		if ( 0 !== strpos( LTAX_Rules::classify( $address ), 'california' ) ) {
			WP_CLI::success( 'No tax: not a California address.' );
			return;
		}

		$rate = LTAX_Rates::for_address( $address, true );

		WP_CLI::success( sprintf( '%s%% %s (source: %s, flag: %s)', $rate['rate'] * 100, $rate['area'], $rate['source'], $rate['flag'] ? $rate['flag'] : 'none' ) );
	}

	/**
	 * List the customers who would get a notice, and send it only when told to.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : Which notice.
	 * ---
	 * options:
	 *   - tax
	 *   - address
	 * ---
	 *
	 * [--customer=<id>]
	 * : Only this customer.
	 *
	 * [--send]
	 * : Send the emails. Without it, nothing is sent. Refused if this site cannot deliver mail.
	 *
	 * [--clear-markers]
	 * : Forget who has already had this notice, so it can be sent again. Sends nothing.
	 *   Honours --customer.
	 *
	 * [--yes]
	 * : Skip the confirmation shown when something is intercepting wp_mail().
	 */
	public function notice( $args, $assoc_args ) {
		$type     = $args[0];
		$customer = isset( $assoc_args['customer'] ) ? (int) $assoc_args['customer'] : 0;

		// A customer id that is not a real one would otherwise fall through to "everybody", so a
		// typo in --customer could re-arm every customer instead of the one that was meant.
		if ( isset( $assoc_args['customer'] ) && $customer < 1 ) {
			WP_CLI::error( '--customer needs a customer id. Leave it out to mean everybody.' );
		}

		// Before recipients(), which is a query over every active subscription and is not needed
		// here -- and honouring --customer, which this branch used to ignore while reporting a
		// count taken from clearing everybody.
		if ( ! empty( $assoc_args['clear-markers'] ) ) {
			$cleared = LTAX_Notices::clear_markers( $type, $customer );
			WP_CLI::success( sprintf( '%d customer(s) can receive the %s notice again.', $cleared, $type ) );
			return;
		}

		$recipients = LTAX_Notices::recipients( $type );

		if ( $customer ) {
			$recipients = array_intersect_key( $recipients, array( $customer => 1 ) );
		}

		if ( empty( $assoc_args['send'] ) ) {
			WP_CLI\Utils\format_items( 'table', $recipients, array( 'id', 'email', 'sent' ) );
			WP_CLI::success( count( $recipients ) . ' customers. Preview only, nothing was sent.' );
			return;
		}

		if ( ! LTAX_Settings::is_on() ) {
			WP_CLI::error( 'Sales tax is off, so these emails would be wrong. Nothing was sent.' );
		}

		/*
		 * Stop before marking anyone. Sending into a site whose wp_mail() has been replaced
		 * reports success, delivers nothing, and leaves every customer recorded as notified.
		 */
		$blocked = LTAX_Notices::mail_is_blocked();

		if ( '' !== $blocked ) {
			WP_CLI::error( sprintf( 'This site cannot send mail: %s. Nothing was sent and nobody was marked.', $blocked ) );
		}

		// An interception is not the same as a blockage -- most SMTP plugins hook pre_wp_mail to
		// deliver. Say so, and let the operator confirm rather than refusing a working site.
		if ( LTAX_Notices::mail_is_intercepted() && empty( $assoc_args['yes'] ) ) {
			WP_CLI::warning( 'Something is intercepting wp_mail() via pre_wp_mail. That is normal for an SMTP plugin, but confirm mail is really going out.' );
			WP_CLI::confirm( sprintf( 'Send the %s notice to %d customer(s)?', $type, count( $recipients ) ), $assoc_args );
		}

		$sent = 0;

		foreach ( $recipients as $recipient ) {
			$sent += LTAX_Notices::send( $type, $recipient ) ? 1 : 0;
		}

		WP_CLI::success( sprintf( '%d sent, %d skipped or failed.', $sent, count( $recipients ) - $sent ) );
	}

	/**
	 * Start charging California sales tax.
	 *
	 * ## OPTIONS
	 *
	 * [--permit-confirmed]
	 * : Required. Confirms Lytrod holds a California seller's permit.
	 *
	 * [--tax-success-plans]
	 * : Tax the Success Plans too.
	 */
	public function on( $args, $assoc_args ) {
		if ( empty( $assoc_args['permit-confirmed'] ) ) {
			WP_CLI::error( "Collecting sales tax needs a California seller's permit. Once Lytrod has confirmed it holds one, run this again with --permit-confirmed." );
		}

		LTAX_Settings::turn_on( ! empty( $assoc_args['tax-success-plans'] ) );
		$this->status();
	}

	/**
	 * Stop charging California sales tax and restore the store's own settings.
	 *
	 * ## OPTIONS
	 *
	 * [--forget-rates]
	 * : Also delete the last known rate kept for each address.
	 *
	 * By default those are kept: they are what a renewal falls back on when the state cannot be
	 * reached, and switching tax off should not throw them away. They are the only rows this
	 * plugin writes that nothing else ever removes, so this is the way to reclaim them.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function off( $args, $assoc_args ) {
		LTAX_Settings::turn_off();

		if ( ! empty( $assoc_args['forget-rates'] ) ) {
			WP_CLI::log( sprintf( 'Rates forgotten: %d rows removed.', LTAX_Rates::purge( true ) ) );
		}

		$this->status();
	}

	/**
	 * Show whether tax is being charged, and on what.
	 */
	public function status() {
		if ( LTAX_Settings::is_on() ) {
			WP_CLI::log( 'California sales tax: ON' );
		} elseif ( 'yes' === get_option( LTAX_Settings::SWITCH_OPTION ) ) {
			WP_CLI::log( 'California sales tax: switched on, starts ' . LTAX_Settings::start_date() );
		} else {
			WP_CLI::log( 'California sales tax: OFF' );
		}

		foreach ( LTAX_Settings::SUCCESS_PLANS as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				WP_CLI::log( sprintf( '  %s: %s', wp_strip_all_tags( $product->get_name() ), 'taxable' === $product->get_tax_status() ? 'taxed' : 'not taxed' ) );
			}
		}
	}
}
