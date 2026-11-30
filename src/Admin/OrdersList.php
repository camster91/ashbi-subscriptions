<?php
/**
 * "Subscriptions" view and a subscription column on the Orders screen, for both order storage modes.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Admin;

use Ashbi\Subscriptions\Domain\Status;
use Ashbi\Subscriptions\Subscription;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Orders screen additions. Subscriptions are ordinary parent orders, so this only filters and labels them.
 */
final class OrdersList {

	private const COLUMN = 'ashbsb_subscription';

	/**
	 * Wire the hooks for the HPOS screen and the classic posts screen.
	 */
	public static function register(): void {
		$hpos = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'woocommerce_page_wc-orders';
		foreach ( array_unique( array( $hpos, 'woocommerce_page_wc-orders' ) ) as $screen ) {
			add_filter( 'views_' . $screen, array( self::class, 'views' ) );
			add_filter( 'manage_' . $screen . '_columns', array( self::class, 'columns' ), 20 );
			add_action( 'manage_' . $screen . '_custom_column', array( self::class, 'render_hpos' ), 10, 2 );
		}
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( self::class, 'filter_args' ) );

		add_filter( 'views_edit-shop_order', array( self::class, 'views' ) );
		add_filter( 'request', array( self::class, 'filter_request' ) );
		add_filter( 'manage_edit-shop_order_columns', array( self::class, 'columns' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'render_posts' ), 10, 2 );
	}

	/**
	 * Whether the screen is showing only subscriptions. A read-only screen filter, so no nonce.
	 */
	public static function is_filtering(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		return isset( $_GET['ashbsb'] ) && is_string( $_GET['ashbsb'] ) && 'subscriptions' === sanitize_key( wp_unslash( $_GET['ashbsb'] ) );
	}

	/**
	 * HPOS list query: keep only subscriptions while filtering.
	 *
	 * @param array $args wc_get_orders() arguments.
	 */
	public static function filter_args( $args ): array {
		$args = (array) $args;
		if ( self::is_filtering() ) {
			$args['meta_key']     = Subscription::STATUS; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin list filter.
			$args['meta_compare'] = 'EXISTS';
		}
		return $args;
	}

	/**
	 * Posts list query: keep only subscriptions while filtering.
	 *
	 * @param array $vars Query vars.
	 */
	public static function filter_request( $vars ): array {
		$vars = (array) $vars;
		if ( 'shop_order' === ( $vars['post_type'] ?? '' ) && self::is_filtering() ) {
			$vars['meta_key']     = Subscription::STATUS; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin list filter.
			$vars['meta_compare'] = 'EXISTS';
		}
		return $vars;
	}

	/**
	 * Add the "Subscriptions (N)" link to the status links above the list.
	 *
	 * @param array $views View links.
	 */
	public static function views( $views ): array {
		$views = (array) $views;
		$found = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => 'any',
				'limit'        => 1,
				'paginate'     => true,
				'return'       => 'ids',
				'meta_key'     => Subscription::STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin count.
				'meta_compare' => 'EXISTS',
			)
		);
		$count = is_object( $found ) && isset( $found->total ) ? (int) $found->total : 0;
		$base  = OrderUtil::custom_orders_table_usage_is_enabled() ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' );

		$views['ashbsb_subscriptions'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( add_query_arg( 'ashbsb', 'subscriptions', $base ) ),
			self::is_filtering() ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Subscriptions', 'ashbi-subscriptions' ),
			esc_html( number_format_i18n( $count ) )
		);
		return $views;
	}

	/**
	 * Add the subscription column after the status column.
	 *
	 * @param array $columns Columns.
	 */
	public static function columns( $columns ): array {
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out[ self::COLUMN ] = __( 'Subscription', 'ashbi-subscriptions' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Subscription', 'ashbi-subscriptions' );
		}
		return $out;
	}

	/**
	 * HPOS column callback.
	 *
	 * @param string   $column Column key.
	 * @param WC_Order $order  Order.
	 */
	public static function render_hpos( $column, $order ): void {
		if ( self::COLUMN === $column && $order instanceof WC_Order ) {
			echo wp_kses_post( self::column_html( $order ) );
		}
	}

	/**
	 * Posts column callback.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order ID.
	 */
	public static function render_posts( $column, $post_id ): void {
		$order = self::COLUMN === $column ? wc_get_order( (int) $post_id ) : false;
		if ( $order instanceof WC_Order ) {
			echo wp_kses_post( self::column_html( $order ) );
		}
	}

	/**
	 * The column's content for one order. Escaped.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function column_html( WC_Order $order ): string {
		$parent_id = (int) $order->get_meta( Subscription::PARENT );
		if ( $parent_id > 0 ) {
			$parent = wc_get_order( $parent_id );
			$label  = sprintf(
				/* translators: %d: parent order number. */
				__( 'Renewal of #%d', 'ashbi-subscriptions' ),
				$parent_id
			);
			return $parent instanceof WC_Order
				? '<a href="' . esc_url( $parent->get_edit_order_url() ) . '">' . esc_html( $label ) . '</a>'
				: esc_html( $label );
		}

		$sub = Subscription::get( $order->get_id() );
		if ( null === $sub ) {
			return '';
		}
		$out  = '<mark class="order-status ashbsb-status ashbsb-status--' . esc_attr( $sub->status() ) . '"><span>' . esc_html( self::label( $sub->status() ) ) . '</span></mark>';
		$next = $sub->next_payment();
		if ( null !== $next && ! Status::is_ended( $sub->status() ) ) {
			$out .= '<br><small>' . esc_html(
				sprintf(
					/* translators: %s: date of the next payment. */
					__( 'Next: %s', 'ashbi-subscriptions' ),
					wp_date( (string) get_option( 'date_format' ), $next->getTimestamp() )
				)
			) . '</small>';
		}
		return $out;
	}

	/**
	 * A store owner's word for a status.
	 *
	 * @param string $status Status.
	 */
	public static function label( string $status ): string {
		switch ( $status ) {
			case Status::ACTIVE:
				return __( 'Active', 'ashbi-subscriptions' );
			case Status::TRIAL:
				return __( 'Free trial', 'ashbi-subscriptions' );
			case Status::PAUSED:
				return __( 'Paused', 'ashbi-subscriptions' );
			case Status::PAST_DUE:
				return __( 'Payment failed', 'ashbi-subscriptions' );
			case Status::PENDING_CANCEL:
				return __( 'Cancels at period end', 'ashbi-subscriptions' );
			case Status::CANCELLED:
				return __( 'Cancelled', 'ashbi-subscriptions' );
			case Status::EXPIRED:
				return __( 'Ended', 'ashbi-subscriptions' );
			default:
				return $status;
		}
	}
}
