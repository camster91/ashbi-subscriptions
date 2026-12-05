<?php
/**
 * The "Subscription" tab on the product edit screen.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Product;

use Ashbi\Subscriptions\Domain\Frequency;
use Ashbi\Subscriptions\Terms;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Product settings: on/off, frequencies, discount and trial.
 */
final class AdminFields {

	/**
	 * Hook into the product data box.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( self::class, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( self::class, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'process' ) );
	}

	/**
	 * Add the tab (simple products only).
	 *
	 * @param array $tabs Product data tabs.
	 */
	public static function tab( array $tabs ): array {
		$tabs['ashbsb'] = array(
			'label'    => __( 'Subscription', 'ashbi-subscriptions' ),
			'target'   => 'ashbsb_product_data',
			'class'    => array( 'show_if_simple' ),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Print the panel.
	 */
	public static function panel(): void {
		global $product_object;
		$product = $product_object instanceof WC_Product ? $product_object : wc_get_product( get_the_ID() );
		if ( ! function_exists( 'woocommerce_wp_checkbox' ) && defined( 'WC_ABSPATH' ) ) {
			include_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		}

		$clean = Plan::sanitize(
			$product instanceof WC_Product
				? array(
					'enabled'     => (string) $product->get_meta( Plan::ENABLED ),
					'frequencies' => (string) $product->get_meta( Plan::FREQUENCIES ),
					'discount'    => (string) $product->get_meta( Plan::DISCOUNT ),
					'trial_days'  => (string) $product->get_meta( Plan::TRIAL_DAYS ),
				)
				: array()
		);

		echo '<div id="ashbsb_product_data" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => 'ashbsb_enabled',
				'label'       => __( 'Subscribe and save', 'ashbi-subscriptions' ),
				'description' => __( 'Let shoppers subscribe to this product.', 'ashbi-subscriptions' ),
				'value'       => $clean['enabled'] ? 'yes' : 'no',
				'cbvalue'     => 'yes',
			)
		);
		echo '</div><div class="options_group"><fieldset class="form-field"><legend>' . esc_html__( 'Delivery options', 'ashbi-subscriptions' ) . '</legend><ul class="wc-radios">';
		foreach ( Frequency::ALLOWED as $unit => $counts ) {
			foreach ( $counts as $count ) {
				$frequency = Frequency::from( $unit, $count );
				printf(
					'<li><label><input type="checkbox" name="ashbsb_frequencies[]" value="%1$s"%2$s> %3$s</label></li>',
					esc_attr( $frequency->key() ),
					checked( in_array( $frequency->key(), $clean['frequencies'], true ), true, false ),
					esc_html( ucfirst( Terms::label( $frequency ) ) )
				);
			}
		}
		echo '</ul></fieldset></div><div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'                => 'ashbsb_discount',
				'label'             => __( 'Discount (%)', 'ashbi-subscriptions' ),
				'description'       => __( 'Taken off the price for subscribers. 0 for none.', 'ashbi-subscriptions' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'value'             => (string) $clean['discount'],
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) Plan::MAX_DISCOUNT,
					'step' => '0.01',
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => 'ashbsb_trial_days',
				'label'             => __( 'Free trial (days)', 'ashbi-subscriptions' ),
				'description'       => __( 'Days before the first payment. 0 for none.', 'ashbi-subscriptions' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'value'             => (string) $clean['trial_days'],
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) Plan::MAX_TRIAL,
					'step' => '1',
				),
			)
		);
		echo '</div><div class="options_group"><p class="form-field"><span class="description">';
		esc_html_e( 'Renewals charge the price at sign-up (including any sale price at that time), minus the discount, until the customer subscribes again. Renewal shipping repeats the first order’s shipping charge. A free trial is given once per customer.', 'ashbi-subscriptions' );
		echo '</span></p></div></div>';
	}

	/**
	 * Save on product save. WooCommerce has already checked the nonce and edit_product capability.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function process( WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product meta box nonce before this hook.
		self::save_from( $product, wp_unslash( $_POST ) );
	}

	/**
	 * Clean form input and write it to the product. The caller saves the product.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $input   Form fields (unslashed).
	 */
	public static function save_from( WC_Product $product, array $input ): void {
		$frequencies = isset( $input['ashbsb_frequencies'] ) && is_array( $input['ashbsb_frequencies'] )
			? array_map( 'sanitize_text_field', array_map( 'strval', $input['ashbsb_frequencies'] ) )
			: array();

		Plan::save(
			$product,
			Plan::sanitize(
				array(
					'enabled'     => isset( $input['ashbsb_enabled'] ) ? sanitize_text_field( (string) $input['ashbsb_enabled'] ) : 'no',
					'frequencies' => $frequencies,
					'discount'    => isset( $input['ashbsb_discount'] ) ? sanitize_text_field( (string) $input['ashbsb_discount'] ) : '0',
					'trial_days'  => isset( $input['ashbsb_trial_days'] ) ? sanitize_text_field( (string) $input['ashbsb_trial_days'] ) : '0',
				)
			)
		);
	}
}
