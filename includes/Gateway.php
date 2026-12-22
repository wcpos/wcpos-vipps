<?php

namespace WCPOS\WooCommercePOS\Vipps;

class Gateway extends \WC_Payment_Gateway {

	private const COMPLETION_LOCK_TTL = 300;

	private ?Api $api = null;
	private ?string $last_completion_error = null;

	public function __construct() {
		$this->id                 = 'wcpos_vipps';
		$this->icon               = '';
		$this->has_fields         = true;
		$this->method_title       = __( 'WCPOS Vipps MobilePay', 'wcpos-vipps' );
		$this->method_description = __( 'Accept payments via Vipps MobilePay QR codes and push notifications.', 'wcpos-vipps' );
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();
		$this->form_fields['phone_flow']['description'] = $this->get_phone_flow_description();
		$this->maybe_import_credentials();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_payment_scripts' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'       => __( 'Enable/Disable', 'wcpos-vipps' ),
				'type'        => 'checkbox',
				'label'       => \sprintf(
					// Translators: %s is the link to WooCommerce POS.
					__( 'Enable Vipps MobilePay for web checkout (not necessary for %s)', 'wcpos-vipps' ),
					'<a href="https://wcpos.com" target="_blank" rel="noopener noreferrer">WooCommerce POS</a>'
				),
				'description' => __( 'This enables the gateway for online store checkout. The POS uses this gateway automatically when configured.', 'wcpos-vipps' ),
				'default'     => 'no',
			),
			'title'       => array(
				'title'    => __( 'Title', 'wcpos-vipps' ),
				'type'     => 'text',
				'default'  => __( 'Vipps MobilePay', 'wcpos-vipps' ),
				'desc_tip' => true,
			),
			'description' => array(
				'title'   => __( 'Description', 'wcpos-vipps' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with Vipps MobilePay via QR code or push notification.', 'wcpos-vipps' ),
			),
			'merchant_serial_number' => array(
				'title' => __( 'Merchant Serial Number', 'wcpos-vipps' ),
				'type'  => 'text',
			),
			'client_id' => array(
				'title' => __( 'Client ID', 'wcpos-vipps' ),
				'type'  => 'password',
			),
			'client_secret' => array(
				'title' => __( 'Client Secret', 'wcpos-vipps' ),
				'type'  => 'password',
			),
			'subscription_key' => array(
				'title' => __( 'Subscription Key', 'wcpos-vipps' ),
				'type'  => 'password',
			),
			'auto_capture' => array(
				'title'   => __( 'Auto Capture', 'wcpos-vipps' ),
				'type'    => 'checkbox',
				'label'   => __( 'Automatically capture payments after authorization', 'wcpos-vipps' ),
				'default' => 'yes',
			),
			'phone_flow' => array(
				'title'       => __( 'Phone payment method', 'wcpos-vipps' ),
				'type'        => 'select',
				'description' => '',
				'default'     => 'push',
				'options'     => array(
					'push'     => __( 'Direct Push', 'wcpos-vipps' ),
					'redirect' => __( 'Web Redirect', 'wcpos-vipps' ),
				),
			),
			'debug' => array(
				'title'   => __( 'Debug Log', 'wcpos-vipps' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable debug logging', 'wcpos-vipps' ),
				'description' => __( 'Log payment events to WooCommerce > Status > Logs and show a live log panel on the checkout screen.', 'wcpos-vipps' ),
				'default' => 'no',
			),
			'test_mode' => array(
				'title'   => __( 'Test Mode', 'wcpos-vipps' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable test mode (apitest.vipps.no)', 'wcpos-vipps' ),
				'default' => 'no',
			),
			'test_merchant_serial_number' => array(
				'title' => __( 'Test Merchant Serial Number', 'wcpos-vipps' ),
				'type'  => 'text',
			),
			'test_client_id' => array(
				'title' => __( 'Test Client ID', 'wcpos-vipps' ),
				'type'  => 'password',
			),
			'test_client_secret' => array(
				'title' => __( 'Test Client Secret', 'wcpos-vipps' ),
				'type'  => 'password',
			),
			'test_subscription_key' => array(
				'title' => __( 'Test Subscription Key', 'wcpos-vipps' ),
				'type'  => 'password',
			),
		);
	}

	/**
	 * Import credentials from the official Vipps WooCommerce plugin on first load.
	 */
	private function maybe_import_credentials(): void {
		if ( $this->get_option( 'client_id' ) || $this->get_option( '_imported_credentials' ) ) {
			return;
		}

		$vipps_settings = get_option( 'woocommerce_vipps_settings', array() );
		if ( empty( $vipps_settings ) ) {
			return;
		}

		$map = array(
			'merchantSerialNumber'        => 'merchant_serial_number',
			'clientId'                    => 'client_id',
			'secret'                      => 'client_secret',
			'Ocp_Apim_Key_eCommerce'      => 'subscription_key',
			'merchantSerialNumber_test'   => 'test_merchant_serial_number',
			'clientId_test'               => 'test_client_id',
			'secret_test'                 => 'test_client_secret',
			'Ocp_Apim_Key_eCommerce_test' => 'test_subscription_key',
		);

		foreach ( $map as $source => $target ) {
			if ( ! empty( $vipps_settings[ $source ] ) ) {
				$this->update_option( $target, $vipps_settings[ $source ] );
			}
		}

		$this->update_option( '_imported_credentials', 'yes' );

		if ( ( $vipps_settings['developermode'] ?? '' ) === 'yes'
			&& ( $vipps_settings['testmode'] ?? '' ) === 'yes' ) {
			$this->update_option( 'test_mode', 'yes' );
		}

		Logger::log( 'Imported credentials from official Vipps plugin' );
	}

	/**
	 * Get an Api instance with the current credentials.
	 */
	public function get_api(): Api {
		if ( null === $this->api ) {
			$test_mode = 'yes' === $this->get_option( 'test_mode' );
			$prefix    = $test_mode ? 'test_' : '';

			$this->api = new Api(
				$this->get_option( $prefix . 'client_id' ),
				$this->get_option( $prefix . 'client_secret' ),
				$this->get_option( $prefix . 'subscription_key' ),
				$this->get_option( $prefix . 'merchant_serial_number' ),
				$test_mode
			);
		}
		return $this->api;
	}

	/**
	 * Only available when credentials are configured.
	 */
	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}

		$prefix = 'yes' === $this->get_option( 'test_mode' ) ? 'test_' : '';

		return ! empty( $this->get_option( $prefix . 'client_id' ) )
			&& ! empty( $this->get_option( $prefix . 'client_secret' ) )
			&& ! empty( $this->get_option( $prefix . 'subscription_key' ) )
			&& ! empty( $this->get_option( $prefix . 'merchant_serial_number' ) );
	}

	/**
	 * Render payment fields. Full QR/push interface only on order-pay page.
	 */
	public function payment_fields(): void {
		if ( $this->description ) {
			echo wpautop( wptexturize( $this->description ) );
		}

		global $wp;
		if ( ! isset( $wp->query_vars['order-pay'] ) ) {
			return;
		}

		?>
		<div id="wcpos-vipps-root"></div>
		<noscript><?php esc_html_e( 'JavaScript is required for Vipps MobilePay payments.', 'wcpos-vipps' ); ?></noscript>
		<?php
	}

	/**
	 * Process the payment. On first call from regular checkout, redirects to order-pay.
	 * On order-pay submission after AJAX payment, completes the order.
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'wcpos-vipps' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$status    = (string) $order->get_meta( '_wcpos_vipps_status' );
		$reference = (string) $order->get_meta( '_wcpos_vipps_reference' );

		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// Payment not yet completed — redirect to order-pay page.
		if ( ! in_array( $status, array( 'AUTHORIZED', 'CAPTURED' ), true ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( true ),
			);
		}

		if ( ! $this->reference_is_for_order( $reference, $order ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( true ),
			);
		}

		$this->get_api()->set_order_id( $order->get_id() );
		$payment = $this->get_api()->get_payment( $reference );
		if ( ! is_array( $payment ) || ! in_array( $payment['state'] ?? '', array( 'AUTHORIZED', 'CAPTURED' ), true ) || ! $this->payment_matches_order( $payment, $order ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( true ),
			);
		}

		if ( ! $this->complete_paid_order( $order, $reference, $payment['state'], $payment ) ) {
			wc_add_notice( __( 'Vipps payment was accepted, but the order could not be completed. Please try again.', 'wcpos-vipps' ), 'error' );
			return array( 'result' => 'failure' );
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/** Check that the payment reference was made for this order. */
	public function reference_is_for_order( string $reference, \WC_Order $order ): bool {
		return 1 === preg_match( '/^wcpos-' . $order->get_id() . '-\d+$/', $reference );
	}

	/** Check that the payment amount and authorization match the order total and currency. */
	public function payment_matches_order( array $payment, \WC_Order $order ): bool {
		$amount = absint( round( (float) $order->get_total() * 100 ) );

		return is_int( $payment['amount']['value'] ?? null )
			&& is_int( $payment['aggregate']['authorizedAmount']['value'] ?? null )
			&& $payment['amount']['value'] === $amount
			&& $payment['aggregate']['authorizedAmount']['value'] === $amount
			&& ( $payment['amount']['currency'] ?? null ) === $order->get_currency()
			&& ( $payment['aggregate']['authorizedAmount']['currency'] ?? null ) === $order->get_currency();
	}

	/** Describe any captured amount that may need to be refunded. */
	public function captured_note( ?array $captured ): string {
		return empty( $captured['value'] ) ? '' : ' ' . sprintf( __( '%1$s %2$s has already been captured and may need to be refunded.', 'wcpos-vipps' ), number_format( $captured['value'] / 100, 2, '.', '' ), $captured['currency'] );
	}

	/** Read the order again because it can change while Vipps answers, returning null if the payment no longer matches. */
	private function reload_matching_order( \WC_Order $order, array $payment, string $reference ): ?\WC_Order {
		// Not every object cache can flush its in-request copy, so also drop each entry the order can come from.
		function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) && wp_cache_flush_runtime();
		foreach ( array( 'posts', 'post_meta', 'order_objects', 'orders_data', 'orders_meta' ) as $group ) {
			wp_cache_delete( $order->get_id(), $group );
			wp_cache_delete( \WC_Cache_Helper::get_cache_prefix( $group ) . $order->get_id(), $group );
		}
		\WC_Cache_Helper::invalidate_cache_group( 'orders' );
		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh instanceof \WC_Order && $this->payment_matches_order( $payment, $fresh ) ) {
			return $fresh;
		}
		$this->last_completion_error = __( 'The Vipps payment does not match this order total. Check the payment in the Vipps portal before taking payment again.', 'wcpos-vipps' );
		Logger::log( $this->last_completion_error, 'ERROR', $order->get_id() );
		$order->add_order_note( sprintf( __( 'Vipps MobilePay payment %s does not match this order total or currency. The order was not completed.', 'wcpos-vipps' ), $reference ) . $this->captured_note( $payment['aggregate']['capturedAmount'] ?? null ) );
		return null;
	}

	/**
	 * Complete a WooCommerce order once Vipps confirms payment.
	 */
	public function complete_paid_order( \WC_Order $order, string $reference, string $state, array $payment ): bool {
		$this->last_completion_error = null;

		if ( $order->is_paid() ) {
			return true;
		}

		if ( '' === trim( $reference ) ) {
			$this->last_completion_error = __( 'Vipps payment reference is missing. Please try again.', 'wcpos-vipps' );
			Logger::log( 'Vipps reference missing; order not completed', 'ERROR', $order->get_id() );
			return false;
		}

		$lock_key = 'wcpos_vipps_complete_lock_' . $order->get_id();
		$lock_val = time() . ':' . wp_generate_uuid4();
		$acquired = add_option( $lock_key, $lock_val, '', 'no' );

		if ( ! $acquired ) {
			$existing = get_option( $lock_key );
			$existing = is_string( $existing ) ? $existing : '';
			$parts    = explode( ':', $existing, 2 );
			$created  = (int) ( $parts[0] ?? 0 );

			if ( $created > 0 && ( time() - $created ) > self::COMPLETION_LOCK_TTL && $this->delete_completion_lock( $lock_key, $existing ) ) {
				$acquired = add_option( $lock_key, $lock_val, '', 'no' );
			}
		}

		if ( ! $acquired ) {
			Logger::log( 'Order completion already in progress', 'INFO', $order->get_id() );
			return $order->is_paid();
		}

		try {
			$order = $this->reload_matching_order( $order, $payment, $reference );
			if ( null === $order ) {
				return false;
			}
			if ( $order->is_paid() ) {
				return true;
			}

			// Auto-capture only authorized payments; captured payments are already settled.
			$captured_reference = (string) $order->get_meta( '_wcpos_vipps_capture_completed_reference' );
			$already_captured   = 'yes' === (string) $order->get_meta( '_wcpos_vipps_capture_completed' ) && $captured_reference === $reference;
			if ( 'AUTHORIZED' === $state && 'yes' === $this->get_option( 'auto_capture' ) && ! $already_captured ) {
				$amount = array(
					'currency' => $order->get_currency(),
					'value'    => absint( round( $order->get_total() * 100 ) ),
				);

				$idempotency_key       = (string) $order->get_meta( '_wcpos_vipps_capture_idempotency_key' );
				$idempotency_reference = (string) $order->get_meta( '_wcpos_vipps_capture_idempotency_reference' );
				if ( '' === $idempotency_key || $idempotency_reference !== $reference ) {
					$idempotency_key = wp_generate_uuid4();
					$order->update_meta_data( '_wcpos_vipps_capture_idempotency_key', $idempotency_key );
					$order->update_meta_data( '_wcpos_vipps_capture_idempotency_reference', $reference );
					$order->save();
				}

				if ( ! is_array( $this->get_api()->capture_payment( $reference, $amount, $idempotency_key ) ) ) {
					$this->last_completion_error = __( 'Vipps payment was accepted, but capture failed. Please try again.', 'wcpos-vipps' );
					Logger::log( 'Vipps capture failed; order not completed', 'ERROR', $order->get_id() );
					return false;
				}

				$order->update_meta_data( '_wcpos_vipps_capture_completed', 'yes' );
				$order->update_meta_data( '_wcpos_vipps_capture_completed_reference', $reference );
				$order->update_meta_data( '_wcpos_vipps_status', 'CAPTURED' );
				$order->save();
				$payment['aggregate']['capturedAmount'] = $amount;
				$order = $this->reload_matching_order( $order, $payment, $reference );
				if ( null === $order ) {
					return false;
				}
			}

			if ( false === $order->payment_complete( $reference ) ) {
				$this->last_completion_error = __( 'Vipps payment was accepted, but WooCommerce could not complete the order. Please try again.', 'wcpos-vipps' );
				Logger::log( 'WooCommerce payment_complete failed', 'ERROR', $order->get_id() );
				return false;
			}

			$order->add_order_note(
				sprintf( __( 'Vipps MobilePay payment completed. Reference: %s', 'wcpos-vipps' ), $reference )
			);

			return true;
		} finally {
			$this->release_completion_lock( $lock_key, $lock_val );
		}
	}

	/**
	 * Get the last terminal completion error, if order completion failed.
	 */
	public function get_last_completion_error(): ?string {
		return $this->last_completion_error;
	}

	/**
	 * Release the order-completion lock only if this request still owns it.
	 */
	private function release_completion_lock( string $lock_key, string $lock_val ): void {
		$stored = get_option( $lock_key );
		if ( ! is_string( $stored ) || $stored !== $lock_val ) {
			return;
		}

		$this->delete_completion_lock( $lock_key, $lock_val );
	}

	/**
	 * Delete a completion lock only when the stored value still matches.
	 */
	private function delete_completion_lock( string $lock_key, string $lock_val ): bool {
		global $wpdb;

		$deleted = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $lock_key,
				'option_value' => $lock_val,
			),
			array( '%s', '%s' )
		);

		if ( $deleted ) {
			wp_cache_delete( $lock_key, 'options' );
		}

		return (bool) $deleted;
	}

	/**
	 * Process refund via Vipps API.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order     = wc_get_order( $order_id );
		$reference = $order->get_meta( '_wcpos_vipps_reference' );

		if ( ! $reference ) {
			return new \WP_Error( 'missing_reference', __( 'No Vipps payment reference found.', 'wcpos-vipps' ) );
		}

		$refund_amount = array(
			'currency' => $order->get_currency(),
			'value'    => absint( round( $amount * 100 ) ),
		);

		$result = $this->get_api()->refund_payment( $reference, $refund_amount );

		if ( null === $result ) {
			return new \WP_Error( 'refund_failed', __( 'Vipps refund request failed.', 'wcpos-vipps' ) );
		}

		$order->add_order_note(
			sprintf(
				__( 'Vipps MobilePay refund of %s processed. Reason: %s', 'wcpos-vipps' ),
				wc_price( $amount ),
				$reason
			)
		);

		return true;
	}

	/**
	 * Get the description for the phone_flow setting based on current value.
	 */
	private function get_phone_flow_description(): string {
		$mode = $this->get_option( 'phone_flow', 'push' );

		if ( 'redirect' === $mode ) {
			return sprintf(
				/* translators: %s: documentation URL */
				__( 'Direct Push sends payment requests straight to the customer\'s Vipps app for a faster checkout. To enable it, contact Vipps and ask them to enable Direct Push on your sales unit. <a href="%s" target="_blank" rel="noopener noreferrer">Learn more</a>', 'wcpos-vipps' ),
				'https://docs.wcpos.com/payment/custom-gateways/vipps-mobilepay#enabling-direct-push'
			);
		}

		return __( 'Payment requests are sent directly to the customer\'s Vipps app.', 'wcpos-vipps' );
	}

	/**
	 * Enqueue frontend payment scripts on the order-pay page.
	 */
	public function enqueue_payment_scripts(): void {
		global $wp;

		if ( ! isset( $wp->query_vars['order-pay'] ) ) {
			return;
		}

		$order_id = absint( $wp->query_vars['order-pay'] );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// The order's own key must be in the request.
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? (string) wc_clean( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return;
		}

		wp_enqueue_style(
			'wcpos-vipps-payment',
			WCPOS_VIPPS_PLUGIN_URL . 'assets/css/payment.css',
			array(),
			WCPOS_VIPPS_VERSION
		);

		wp_enqueue_script(
			'wcpos-vipps-payment',
			WCPOS_VIPPS_PLUGIN_URL . 'assets/dist/payment.js',
			array(),
			WCPOS_VIPPS_VERSION,
			true
		);

		wp_localize_script( 'wcpos-vipps-payment', 'wcposVippsData', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'orderId' => $order_id,
			'token'   => AjaxHandler::generate_token( $order_id ),
			'debug'         => 'yes' === $this->get_option( 'debug' ),
			'phoneFlowMode' => $this->get_option( 'phone_flow', 'push' ),
			'strings'       => array(
				'generatingQr'      => __( 'Generating QR code...', 'wcpos-vipps' ),
				'sendingPush'       => __( 'Sending payment request...', 'wcpos-vipps' ),
				'waitingForPayment' => __( 'Waiting for payment...', 'wcpos-vipps' ),
				'paymentSuccess'    => __( 'Payment successful!', 'wcpos-vipps' ),
				'paymentFailed'     => __( 'Payment failed. Please try again.', 'wcpos-vipps' ),
				'paymentCancelled'  => __( 'Payment cancelled.', 'wcpos-vipps' ),
				'paymentExpired'    => __( 'Payment expired. Please try again.', 'wcpos-vipps' ),
				'networkError'      => __( 'Network error. Please check your connection.', 'wcpos-vipps' ),
				'phoneRequired'     => __( 'Please enter a phone number.', 'wcpos-vipps' ),
				'showLog'           => __( 'Show Log', 'wcpos-vipps' ),
				'hideLog'           => __( 'Hide Log', 'wcpos-vipps' ),
				'phoneLabel'        => __( 'Phone number (optional)', 'wcpos-vipps' ),
				'phonePlaceholder'  => __( 'e.g. 4712345678', 'wcpos-vipps' ),
			),
		) );
	}
}
