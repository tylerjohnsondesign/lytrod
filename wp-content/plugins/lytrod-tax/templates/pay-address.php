<?php
/**
 * Billing address step, shown before the payment form for an existing order.
 *
 * @package lytrod-tax
 *
 * @var WC_Order $order Order being paid.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$country = LTAX_Order_Pay::value( $order, 'billing_country' );
$country = $country ? $country : 'US';
?>
<form method="post" class="woocommerce-address-fields">
	<h3><?php esc_html_e( 'Billing address', 'lytrod-tax' ); ?></h3>
	<p><?php esc_html_e( 'We need your billing address to work out sales tax. You will see the final total before you pay.', 'lytrod-tax' ); ?></p>

	<div class="woocommerce-billing-fields__field-wrapper">
		<?php
		foreach ( LTAX_Order_Pay::fields( $country ) as $name => $field ) {
			$field['country'] = $country;
			woocommerce_form_field( $name, $field, 'billing_country' === $name ? $country : LTAX_Order_Pay::value( $order, $name ) );
		}
		?>
	</div>

	<?php wp_nonce_field( 'ltax_address_' . $order->get_id(), 'ltax_address_nonce' ); ?>
	<button type="submit" class="button alt"><?php esc_html_e( 'Continue to payment', 'lytrod-tax' ); ?></button>
</form>
