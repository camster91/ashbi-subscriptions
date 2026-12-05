<?php
/**
 * Shared parts of the subscription emails.
 *
 * @package AshbiSubscriptions
 */

declare( strict_types=1 );

namespace Ashbi\Subscriptions\Emails;

use Ashbi\Subscriptions\Renewal\Schedule;
use Ashbi\Subscriptions\Subscription;
use WC_Email;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * A customer email about one subscription, sent to its first order's billing address.
 * Templates live in templates/emails/ashbsb-*.php and can be overridden by a theme (woocommerce/emails/ashbsb-*.php).
 */
abstract class EmailBase extends WC_Email {

	/**
	 * The subscription being emailed about.
	 *
	 * @var Subscription|null
	 */
	protected ?Subscription $subscription = null;

	/**
	 * Set the shared properties, then let WooCommerce load the settings.
	 *
	 * @param string $id          Email id.
	 * @param string $title       Title in WooCommerce → Settings → Emails.
	 * @param string $description Description there.
	 * @param string $template    Template name without the ashbsb- prefix and extension, e.g. 'renewal-reminder'.
	 */
	protected function setup( string $id, string $title, string $description, string $template ): void {
		$this->id             = $id;
		$this->customer_email = true;
		$this->title          = $title;
		$this->description    = $description;
		$this->template_base  = ASHBSB_DIR . 'templates/';
		$this->template_html  = 'emails/ashbsb-' . $template . '.php';
		$this->template_plain = 'emails/plain/ashbsb-' . $template . '.php';
		$this->placeholders   = array(
			'{site_title}' => $this->get_blogname(),
		);
		parent::__construct();
	}

	/**
	 * Send this email for a subscription.
	 *
	 * @param Subscription $sub Subscription.
	 */
	public function trigger( $sub ): void {
		if ( ! $sub instanceof Subscription ) {
			return;
		}
		$this->setup_locale();
		$this->subscription = $sub;
		$this->object       = $sub->order();
		$this->recipient    = $this->object instanceof WC_Order ? $this->object->get_billing_email() : '';
		if ( $this->is_enabled() && '' !== $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * Template variables.
	 */
	protected function template_args( bool $plain ): array {
		// When it will next be billed (for a timed pause: when the pause ends), else the stored date
		// (for a period-end cancel: the last day of the paid period).
		$next  = null !== $this->subscription ? ( Schedule::billing_time( $this->subscription ) ?? $this->subscription->next_payment() ) : null;
		$until = null !== $this->subscription ? $this->subscription->pause_until() : null;
		return array(
			'subscription'       => $this->subscription,
			'order'              => $this->object,
			'next_date'          => null !== $next ? (string) wp_date( (string) get_option( 'date_format' ), $next->getTimestamp() ) : '',
			'pause_until_date'   => null !== $until ? (string) wp_date( (string) get_option( 'date_format' ), $until->getTimestamp() ) : '',
			'account_url'        => (string) wc_get_page_permalink( 'myaccount' ),
			'pay_url'            => $this->pay_url(),
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	/**
	 * The pay link of the unpaid renewal order, or ''.
	 */
	protected function pay_url(): string {
		$id    = null !== $this->subscription ? $this->subscription->unpaid_renewal_id() : 0;
		$order = $id > 0 ? wc_get_order( $id ) : false;
		return $order instanceof WC_Order ? (string) $order->get_checkout_payment_url() : '';
	}

	/**
	 * HTML body.
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain text body.
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}
}
