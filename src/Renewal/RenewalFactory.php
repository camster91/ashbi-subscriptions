<?php
/**
 * Builds a renewal order from a subscription's parent order.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Renewal;

use Ashbi\Subscriptions\Checkout\OrderCapture;
use Ashbi\Subscriptions\Subscription;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * A renewal is a normal WooCommerce order: same customer, addresses, payment method, subscription lines at the
 * agreed price, and shipping. One-time lines from the first order are never renewed. Tax is recalculated.
 */
final class RenewalFactory {

	public const DUE = '_ashbsb_renewal_due';

	/**
	 * Create the renewal order (status pending).
	 *
	 * @param Subscription      $sub Subscription.
	 * @param DateTimeImmutable $due The billing date this order is for.
	 * @throws RuntimeException When the parent has no subscription lines.
	 */
	public static function create( Subscription $sub, DateTimeImmutable $due ): WC_Order {
		$parent = Subscription::fresh_order( $sub->id() );
		$lines  = array();
		foreach ( null !== $parent ? $parent->get_items() : array() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && '' !== (string) $item->get_meta( OrderCapture::LINE_FREQUENCY ) ) {
				$lines[] = $item;
			}
		}
		if ( null === $parent || array() === $lines ) {
			throw new RuntimeException( 'The subscription has no subscription lines to renew.' );
		}

		$order = wc_create_order(
			array(
				'customer_id' => $parent->get_customer_id(),
				'created_via' => 'ashbsb_renewal',
				'status'      => 'pending',
			)
		);
		if ( is_wp_error( $order ) ) {
			throw new RuntimeException( $order->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- logged, never printed.
		}
		$order->set_address( $parent->get_address( 'billing' ), 'billing' );
		$order->set_address( $parent->get_address( 'shipping' ), 'shipping' );
		$order->set_currency( $parent->get_currency() );
		$order->set_prices_include_tax( $parent->get_prices_include_tax() );
		$order->set_payment_method( $parent->get_payment_method() );
		$order->set_payment_method_title( $parent->get_payment_method_title() );

		foreach ( $lines as $line ) {
			$qty     = max( 1, (int) $line->get_quantity() );
			$stored  = (string) $line->get_meta( OrderCapture::UNIT_PRICE );
			$unit    = '' !== $stored ? (float) $stored : (float) $line->get_subtotal() / $qty;
			$amount  = (float) wc_format_decimal( $unit * $qty, wc_get_price_decimals() );
			$product = $line->get_product();
			$item    = new WC_Order_Item_Product();
			$item->set_props(
				array(
					'name'         => $line->get_name(),
					'product_id'   => $line->get_product_id(),
					'variation_id' => $line->get_variation_id(),
					'quantity'     => $qty,
					'tax_class'    => $product ? $product->get_tax_class() : $line->get_tax_class(),
					'subtotal'     => $amount,
					'total'        => $amount,
				)
			);
			$item->add_meta_data( OrderCapture::LINE_FREQUENCY, (string) $line->get_meta( OrderCapture::LINE_FREQUENCY ), true );
			$item->add_meta_data( OrderCapture::UNIT_PRICE, wc_format_decimal( $unit ), true );
			$order->add_item( $item );
		}

		foreach ( $parent->get_items( 'shipping' ) as $line ) {
			if ( ! $line instanceof WC_Order_Item_Shipping ) {
				continue;
			}
			$ship = new WC_Order_Item_Shipping();
			$ship->set_props(
				array(
					'method_title' => $line->get_method_title(),
					'method_id'    => $line->get_method_id(),
					'instance_id'  => $line->get_instance_id(),
					'total'        => $line->get_total(),
				)
			);
			$order->add_item( $ship );
		}

		$order->update_meta_data( Subscription::PARENT, (string) $sub->id() );
		$order->update_meta_data( self::DUE, $due->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
		$order->calculate_totals();
		$order->save();

		$parent->add_order_note(
			sprintf(
				/* translators: 1: renewal order number, 2: billing date. */
				__( 'Renewal order #%1$d created for %2$s.', 'ashbi-subscriptions' ),
				$order->get_id(),
				wp_date( (string) get_option( 'date_format' ), $due->getTimestamp() )
			)
		);
		return $order;
	}
}
