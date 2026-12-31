<?php
/**
 * One-time emails about California sales tax. Sent only by `wp lytrod-tax notice`.
 *
 * @package lytrod-tax
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTAX_Notices {

	/**
	 * Customers with an active subscription who should get a notice.
	 *
	 * @param string $type tax (California address) or address (no usable address).
	 * @return array Customer ID => id, email, name, sent.
	 */
	public static function recipients( $type ) {
		$customers = array();

		foreach ( wcs_get_subscriptions(
			array(
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'active',
			)
		) as $subscription ) {
			$id = $subscription->get_customer_id();

			if ( ! $id || isset( $customers[ $id ] ) || ! is_email( $subscription->get_billing_email() ) ) {
				continue;
			}

			// Neither notice applies to someone who only has products that are not taxed.
			if ( ! LTAX_Calculator::has_taxable_items( $subscription ) ) {
				continue;
			}

			$source = LTAX_Renewals::address_source( $subscription );
			$where  = $source ? LTAX_Rules::classify( LTAX_Calculator::address_of( $source ) ) : 'unknown';

			if ( ( 'tax' === $type && 0 === strpos( $where, 'california' ) ) || ( 'address' === $type && 'unknown' === $where ) ) {
				$customers[ $id ] = array(
					'id'    => $id,
					'email' => $subscription->get_billing_email(),
					'name'  => $subscription->get_billing_first_name(),
					'sent'  => (string) get_user_meta( $id, self::marker( $type ), true ),
				);
			}
		}

		return $customers;
	}

	/**
	 * Send one notice, unless this customer has already had it.
	 *
	 * @param string $type     tax or address.
	 * @param array  $customer From recipients().
	 * @return bool
	 */
	public static function send( $type, $customer ) {
		if ( $customer['sent'] ) {
			return false;
		}

		$copy = self::copy( $type );
		/* translators: %s: customer first name. */
		$html = '<p>' . esc_html( $customer['name'] ? sprintf( __( 'Hello %s,', 'lytrod-tax' ), $customer['name'] ) : __( 'Hello,', 'lytrod-tax' ) ) . '</p>';

		foreach ( $copy['body'] as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		$mailer  = WC()->mailer();
		$args    = array(
			'heading' => $copy['subject'],
			'cta'     => array(
				'label' => $copy['button'],
				'url'   => LTAX_Renewals::address_url(),
			),
		);
		$message = function_exists( 'lytrod_emails_wrap' ) ? lytrod_emails_wrap( $html, $args ) : $mailer->wrap_message( $copy['subject'], $html );

		/*
		 * Refuse rather than record a send that cannot have happened.
		 *
		 * wp_mail() is a pluggable function. A plugin that replaces it -- disable-emails is active
		 * on this install -- can return true without delivering anything, and WC_Emails::send()
		 * passes that boolean straight back. Marking the customer on a truthy return would then
		 * stamp everyone as notified, and the guard at the top of this method would block the real
		 * send for good.
		 */
		$blocked = self::mail_is_blocked();

		if ( '' !== $blocked ) {
			return false;
		}

		if ( ! $mailer->send( $customer['email'], $copy['subject'], $message ) ) {
			return false;
		}

		update_user_meta( $customer['id'], self::marker( $type ), current_time( 'mysql' ) );

		return true;
	}

	/**
	 * Why mail cannot leave this site, or '' when it can.
	 *
	 * Detected generically: if wp_mail() is declared anywhere other than core's pluggable.php,
	 * something has replaced it. That catches disable-emails and anything like it without naming
	 * plugins one by one. The pre_wp_mail short-circuit is checked too.
	 *
	 * @return string Reason, or '' when mail is deliverable.
	 */
	public static function mail_is_blocked() {
		try {
			$declared = wp_normalize_path( ( new ReflectionFunction( 'wp_mail' ) )->getFileName() );
		} catch ( ReflectionException $e ) {
			return '';
		}

		if ( false !== strpos( $declared, 'wp-includes/pluggable.php' ) ) {
			return '';
		}

		/* translators: %s: path to the file that redefines wp_mail(). */
		return sprintf( __( 'wp_mail() has been replaced by %s', 'lytrod-tax' ), $declared );
	}

	/**
	 * Whether something is intercepting wp_mail() without replacing it.
	 *
	 * Not the same as being unable to send: plenty of mailers hook pre_wp_mail precisely in order
	 * to deliver. It is worth saying out loud before a bulk send, but refusing outright would
	 * block a site whose mail works fine.
	 *
	 * @return bool
	 */
	public static function mail_is_intercepted() {
		return (bool) has_filter( 'pre_wp_mail' );
	}

	/**
	 * Forget that a notice was sent, so it can be sent again.
	 *
	 * Needed because a run against a site that could not actually send would otherwise leave
	 * customers permanently marked, with no way back except editing user meta by hand.
	 *
	 * @param string $type        tax or address.
	 * @param int    $customer_id Limit to one customer, or 0 for everybody.
	 * @return int Number of customers cleared.
	 */
	public static function clear_markers( $type, $customer_id = 0 ) {
		$customer_id = (int) $customer_id;

		if ( $customer_id > 0 ) {
			// One customer. Only report a clear if there was actually something to clear.
			$had = '' !== (string) get_user_meta( $customer_id, self::marker( $type ), true );

			delete_user_meta( $customer_id, self::marker( $type ) );

			return $had ? 1 : 0;
		}

		$users = get_users(
			array(
				'meta_key' => self::marker( $type ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'   => 'ID',
			)
		);

		foreach ( $users as $user_id ) {
			delete_user_meta( $user_id, self::marker( $type ) );
		}

		return count( $users );
	}

	private static function marker( $type ) {
		return '_ltax_notice_' . $type;
	}

	/**
	 * DRAFT wording. The client must approve it before anything is sent.
	 *
	 * @param string $type tax or address.
	 * @return array
	 */
	private static function copy( $type ) {
		if ( 'address' === $type ) {
			return array(
				'subject' => __( 'Please add your billing address', 'lytrod-tax' ),
				'body'    => array(
					__( 'We do not have a billing address for your Lytrod software license.', 'lytrod-tax' ),
					__( 'California now charges sales tax on software. We need your address to work out whether it applies to your next renewal. If you are outside California, we will not charge California sales tax.', 'lytrod-tax' ),
					__( 'Please sign in and add your billing address before your next renewal.', 'lytrod-tax' ),
				),
				'button'  => __( 'Add your billing address', 'lytrod-tax' ),
			);
		}

		return array(
			'subject' => __( 'California sales tax on your software license', 'lytrod-tax' ),
			'body'    => array(
				__( 'Since January 1, 2027, California charges sales tax on software. This includes license renewals.', 'lytrod-tax' ),
				__( 'Your license price has not changed. Your next renewal will include state and local sales tax, based on your billing address. We will show the estimated tax and total in your renewal reminder.', 'lytrod-tax' ),
				__( 'If your billing address has changed, please update it before your next renewal.', 'lytrod-tax' ),
			),
			'button'  => __( 'Check your billing address', 'lytrod-tax' ),
		);
	}
}
