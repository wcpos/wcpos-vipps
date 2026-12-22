<?php

namespace WCPOS\WooCommercePOS\Vipps\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\Vipps\AjaxHandler;
use WCPOS\WooCommercePOS\Vipps\Api;
use WCPOS\WooCommercePOS\Vipps\Gateway;

/**
 * An order is completed only when the payment Vipps reports is for the order's own
 * total and currency.
 */
class PaymentAmountTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const ORDER_ID  = 42;
	private const ORDER_KEY = 'wc_order_TestKey42';
	private const REFERENCE = 'wcpos-42-1700000000';
	private const MISMATCH_MESSAGE = 'The Vipps payment does not match this order total. Check the payment in the Vipps portal before taking payment again.';
	private const MISMATCH_NOTE = 'Vipps MobilePay payment ' . self::REFERENCE . ' does not match this order total or currency. The order was not completed.';
	private const CAPTURED_NOTE = ' 250.00 NOK has already been captured and may need to be refunded.';

	private $stored;
	private $cached = null;
	private $cached_in = array( 'orders' );
	private $deleted = array();
	private $can_flush = true;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\WC_Cache_Helper::$invalidated = array();

		Functions\stubs( array(
			'add_action'          => null,
			'absint'              => function ( $v ) { return abs( intval( $v ) ); },
			'sanitize_text_field' => function ( $v ) { return trim( strip_tags( $v ) ); },
			'apply_filters'       => true,
			'wp_salt'             => 'fixed_salt_for_testing',
			'wp_hash'             => 'md5',
			'__'                  => function ( $text ) { return $text; },
			'get_transient'       => false,
			'set_transient'       => null,
			'delete_transient'    => null,
			'get_option'          => false,
			'add_option'          => true,
			'wp_generate_uuid4'   => 'test-uuid-1234',
			'delete_option'       => null,
			'wc_add_notice'       => null,
			'wp_cache_delete'     => function ( $key, $group ) {
				if ( ( in_array( $group, array( 'posts', 'post_meta' ), true ) && self::ORDER_ID === $key )
					|| ( in_array( $group, array( 'order_objects', 'orders_data', 'orders_meta' ), true ) && 'wc_cache_' . $group . '_' . self::ORDER_ID === $key ) ) {
					$this->deleted[] = $group;
				}
				return true;
			},
		) );
		if ( 'test_check_status_completes_an_order_on_wordpress_without_a_runtime_flush' !== $this->name() ) {
			Functions\expect( 'wp_cache_supports' )->with( 'flush_runtime' )->andReturnUsing( function () {
				return $this->can_flush;
			} );
			Functions\stubs( array( 'wp_cache_flush_runtime' => function () {
				$this->assertTrue( $this->can_flush );
				$this->cached = null;
				return true;
			} ) );
		}
		Functions\expect( 'wc_get_order' )->with( self::ORDER_ID )->andReturnUsing( function () {
			$this->assertSame( array(), array_diff( \WC_Cache_Helper::$invalidated, array( 'orders' ) ) );
			if ( ! array_diff( $this->cached_in, \WC_Cache_Helper::$invalidated, $this->deleted ) ) {
				$this->cached = null;
			}
			\WC_Cache_Helper::$invalidated = array();
			$this->deleted = array();
			return $this->cached ??= $this->stored;
		} );

		$mock_logger = \Mockery::mock();
		$mock_logger->shouldReceive( 'info', 'error' )->zeroOrMoreTimes();
		Functions\stubs( array( 'wc_get_logger' => $mock_logger ) );

		$_POST = array(
			'order_id' => (string) self::ORDER_ID,
			'token'    => substr( md5( 'wcpos_vipps_' . self::ORDER_ID . '|' . self::ORDER_KEY . 'fixed_salt_for_testing' ), 0, 10 ),
		);
	}

	protected function tearDown(): void {
		$_POST = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function payment( int $value, string $currency = 'NOK', ?int $authorized = null ): array {
		return array(
			'state'     => 'AUTHORIZED',
			'amount'    => array( 'currency' => $currency, 'value' => $value ),
			'aggregate' => array(
				'authorizedAmount' => array( 'currency' => $currency, 'value' => $authorized ?? $value ),
			),
		);
	}

	/**
	 * @return array<string, array{0: array}>
	 */
	public static function mismatched_payments(): array {
		$no_amount = self::payment( 25000 );
		unset( $no_amount['amount'] );
		$no_aggregate = self::payment( 25000 );
		unset( $no_aggregate['aggregate'] );
		$no_currency = self::payment( 25000 );
		unset( $no_currency['amount']['currency'] );
		$captured = self::payment( 10000 );
		$captured['state'] = 'CAPTURED';
		$authorized_currency = self::payment( 25000 );
		$authorized_currency['aggregate']['authorizedAmount']['currency'] = 'DKK';

		return array(
			'amount below the order total'     => array( self::payment( 10000 ) ),
			'amount above the order total'     => array( self::payment( 30000 ) ),
			'another currency'                 => array( self::payment( 25000, 'DKK' ) ),
			'authorized less than the amount'  => array( self::payment( 25000, 'NOK', 10000 ) ),
			'amount missing'                   => array( $no_amount ),
			'aggregate missing'                => array( $no_aggregate ),
			'currency missing'                 => array( $no_currency ),
			'captured below the order total'   => array( $captured ),
			'authorized in another currency'   => array( $authorized_currency ),
		);
	}

	/**
	 * @dataProvider mismatched_payments
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'mismatched_payments' )]
	public function test_check_status_does_not_complete_an_order_whose_total_the_payment_does_not_match( array $payment ): void {
		$order = $this->order( 250.00 );
		$order->shouldReceive( 'update_meta_data' )->never();
		$order->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once();

		$api = $this->api( $payment );
		$api->shouldReceive( 'capture_payment' )->never();
		$this->use_gateway( $api );

		Functions\expect( 'wp_send_json_success' )->never();
		Functions\expect( 'wp_send_json_error' )->once();

		( new AjaxHandler() )->ajax_check_status();
	}

	public function test_check_status_completes_an_order_whose_total_the_payment_matches(): void {
		$order = $this->order( 250.00 );
		$order->shouldReceive( 'update_meta_data' )->with( '_wcpos_vipps_status', 'AUTHORIZED' )->once();
		$order->shouldReceive( 'payment_complete' )->once()->with( self::REFERENCE )->andReturn( true );
		$order->shouldReceive( 'add_order_note' )->once();

		$this->use_gateway( $this->api( self::payment( 25000 ) ) );

		Functions\expect( 'wp_send_json_error' )->never();
		Functions\expect( 'wp_send_json_success' )->once()->with( \Mockery::on( function ( $data ) {
			return true === $data['completed'];
		} ) );

		( new AjaxHandler() )->ajax_check_status();
	}

	public static function changes_during_lookup(): array {
		return array(
			'higher total without capture' => array( 1000.00, 'NOK', 'no' ),
			'higher total with capture'    => array( 1000.00, 'NOK', 'yes' ),
			'new currency without capture' => array( 250.00, 'EUR', 'no' ),
			'new currency with capture'    => array( 250.00, 'EUR', 'yes' ),
		);
	}

	/**
	 * @dataProvider changes_during_lookup
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'changes_during_lookup' )]
	public function test_check_status_does_not_complete_an_order_changed_during_the_lookup( float $total, string $currency, string $auto_capture ): void {
		$order   = $this->order( 250.00 );
		$changed = $this->order( $total, $currency );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_status', 'AUTHORIZED' );
		$order->shouldReceive( 'payment_complete' )->never();
		$changed->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once();

		$api = $this->api( self::payment( 25000 ), $changed );
		$api->shouldReceive( 'capture_payment' )->never();
		$this->use_gateway( $api, $auto_capture );

		Functions\expect( 'wp_send_json_success' )->never();
		Functions\expect( 'wp_send_json_error' )->once()->with( \Mockery::on( function ( $data ) {
			return self::MISMATCH_MESSAGE === $data['message'] && false === $data['completed'];
		} ) );

		( new AjaxHandler() )->ajax_check_status();
	}

	public static function changes_during_capture(): array {
		return array(
			'higher total' => array( 1000.00, 'NOK' ),
			'new currency' => array( 250.00, 'EUR' ),
		);
	}

	/**
	 * @dataProvider changes_during_capture
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'changes_during_capture' )]
	public function test_check_status_does_not_complete_an_order_changed_during_the_capture( float $total, string $currency ): void {
		$order   = $this->order( 250.00 );
		$changed = $this->order( $total, $currency );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_status', 'AUTHORIZED' );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_capture_idempotency_key', 'test-uuid-1234' );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_capture_idempotency_reference', self::REFERENCE );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_capture_completed', 'yes' );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_capture_completed_reference', self::REFERENCE );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_status', 'CAPTURED' );
		$order->shouldReceive( 'save' )->times( 3 );
		$order->shouldReceive( 'payment_complete' )->never();
		$changed->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( self::MISMATCH_NOTE . self::CAPTURED_NOTE );

		$api = $this->api( self::payment( 25000 ) );
		$api->shouldReceive( 'capture_payment' )->once()
			->with( self::REFERENCE, array( 'currency' => 'NOK', 'value' => 25000 ), 'test-uuid-1234' )
			->andReturnUsing( function () use ( $changed ) {
				$this->stored = $changed;
				return array();
			} );
		$this->use_gateway( $api, 'yes' );

		Functions\expect( 'wp_send_json_success' )->never();
		Functions\expect( 'wp_send_json_error' )->once()->with( \Mockery::on( function ( $data ) {
			return self::MISMATCH_MESSAGE === $data['message'] && false === $data['completed'];
		} ) );

		( new AjaxHandler() )->ajax_check_status();
	}

	public function test_check_status_captures_and_completes_the_order_as_it_is_after_the_capture(): void {
		$order = $this->order( 250.00 );
		$fresh = $this->order( 250.00 );
		$order->shouldReceive( 'update_meta_data' )->zeroOrMoreTimes();
		$order->shouldReceive( 'payment_complete' )->never();
		$fresh->shouldReceive( 'payment_complete' )->once()->with( self::REFERENCE )->andReturn( true );
		$fresh->shouldReceive( 'add_order_note' )->once();

		$api = $this->api( self::payment( 25000 ) );
		$api->shouldReceive( 'capture_payment' )->once()
			->with( self::REFERENCE, array( 'currency' => 'NOK', 'value' => 25000 ), 'test-uuid-1234' )
			->andReturnUsing( function () use ( $fresh ) {
				$this->stored = $fresh;
				return array();
			} );
		$this->use_gateway( $api, 'yes' );

		Functions\expect( 'wp_send_json_error' )->never();
		Functions\expect( 'wp_send_json_success' )->once()->with( \Mockery::on( function ( $data ) {
			return true === $data['completed'];
		} ) );

		( new AjaxHandler() )->ajax_check_status();
	}

	public static function order_caches(): array {
		return array(
			'order object' => array( array( 'orders' ) ),
			'order tables' => array( array( 'order_objects', 'orders_data', 'orders_meta' ) ),
			'posts'        => array( array( 'orders', 'posts', 'post_meta' ) ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'order_caches' )]
	public function test_check_status_does_not_complete_an_order_changed_during_the_lookup_with_any_object_cache( array $cached_in ): void {
		$this->cached_in = $cached_in;
		$this->can_flush = false;
		$this->test_check_status_does_not_complete_an_order_changed_during_the_lookup( 1000.00, 'NOK', 'yes' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'order_caches' )]
	public function test_check_status_does_not_complete_an_order_changed_during_the_capture_with_any_object_cache( array $cached_in ): void {
		$this->cached_in = $cached_in;
		$this->can_flush = false;
		$this->test_check_status_does_not_complete_an_order_changed_during_the_capture( 1000.00, 'NOK' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'order_caches' )]
	public function test_check_status_completes_an_unchanged_order_with_any_object_cache( array $cached_in ): void {
		$this->cached_in = $cached_in;
		$this->can_flush = false;
		$this->test_check_status_captures_and_completes_the_order_as_it_is_after_the_capture();
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_check_status_completes_an_order_on_wordpress_without_a_runtime_flush(): void {
		$this->assertFalse( function_exists( 'wp_cache_supports' ) );
		$this->assertFalse( function_exists( 'wp_cache_flush_runtime' ) );
		$this->test_check_status_captures_and_completes_the_order_as_it_is_after_the_capture();
	}

	public static function mismatch_notes(): array {
		return array(
			'captured at first check'   => array( 25000, false, self::MISMATCH_NOTE . self::CAPTURED_NOTE ),
			'zero at first check'       => array( 0, false, self::MISMATCH_NOTE ),
			'captured during lookup'    => array( 25000, true, self::MISMATCH_NOTE . self::CAPTURED_NOTE ),
			'zero during lookup'        => array( 0, true, self::MISMATCH_NOTE ),
			'captured amount missing'   => array( null, true, self::MISMATCH_NOTE ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'mismatch_notes' )]
	public function test_the_mismatch_note_names_a_captured_amount( ?int $captured, bool $changed_during_lookup, string $note ): void {
		$payment = self::payment( 25000 );
		if ( null !== $captured ) {
			$payment['aggregate']['capturedAmount'] = array( 'currency' => 'NOK', 'value' => $captured );
		}
		$order = $this->order( $changed_during_lookup ? 250.00 : 1000.00 );
		$order->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( $note );
		$changed = null;
		if ( $changed_during_lookup ) {
			$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_status', 'AUTHORIZED' );
			$changed = $this->order( 1000.00 );
			$changed->shouldReceive( 'payment_complete' )->never();
		}

		$api = $this->api( $payment, $changed );
		$api->shouldReceive( 'capture_payment' )->never();
		$this->use_gateway( $api );
		Functions\expect( 'wp_send_json_success' )->never();
		Functions\expect( 'wp_send_json_error' )->once();

		( new AjaxHandler() )->ajax_check_status();
	}

	/**
	 * @dataProvider changes_during_lookup
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'changes_during_lookup' )]
	public function test_process_payment_does_not_complete_an_order_changed_during_the_lookup( float $total, string $currency, string $auto_capture ): void {
		$order   = $this->order( 250.00 );
		$changed = $this->order( $total, $currency );
		$order->shouldReceive( 'payment_complete' )->never();
		$changed->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once();

		$api = $this->api( self::payment( 25000 ), $changed );
		$api->shouldReceive( 'capture_payment' )->never();
		$gateway = $this->use_gateway( $api, $auto_capture );

		$result = $gateway->process_payment( self::ORDER_ID );
		$this->assertSame( 'failure', $result['result'] );
	}

	public function test_check_status_does_not_complete_an_order_deleted_during_the_lookup(): void {
		$order = $this->order( 250.00 );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_status', 'AUTHORIZED' );
		$order->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once();

		$api = $this->api( self::payment( 25000 ), false );
		$api->shouldReceive( 'capture_payment' )->never();
		$this->use_gateway( $api, 'yes' );

		Functions\expect( 'wp_send_json_success' )->never();
		Functions\expect( 'wp_send_json_error' )->once()->with( \Mockery::on( function ( $data ) {
			return self::MISMATCH_MESSAGE === $data['message'] && false === $data['completed'];
		} ) );

		( new AjaxHandler() )->ajax_check_status();
	}

	public function test_check_status_does_not_complete_twice_when_another_request_paid_the_order(): void {
		$order = $this->order( 250.00 );
		$paid  = $this->order( 250.00, 'NOK', true );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_wcpos_vipps_status', 'AUTHORIZED' );
		$order->shouldReceive( 'payment_complete' )->never();
		$paid->shouldReceive( 'payment_complete' )->never();

		$api = $this->api( self::payment( 25000 ), $paid );
		$api->shouldReceive( 'capture_payment' )->never();
		$this->use_gateway( $api, 'yes' );

		Functions\expect( 'wp_send_json_error' )->never();
		Functions\expect( 'wp_send_json_success' )->once()->with( \Mockery::on( function ( $data ) {
			return true === $data['completed'];
		} ) );

		( new AjaxHandler() )->ajax_check_status();
	}

	private function order( float $total, string $currency = 'NOK', bool $is_paid = false ): \Mockery\MockInterface {
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( self::ORDER_ID );
		$order->shouldReceive( 'get_order_key' )->andReturn( self::ORDER_KEY );
		$order->shouldReceive( 'get_meta' )->with( '_wcpos_vipps_reference' )->andReturn( self::REFERENCE );
		$order->shouldReceive( 'get_meta' )->with( '_wcpos_vipps_status' )->andReturn( 'AUTHORIZED' );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'is_paid' )->andReturn( $is_paid );
		$order->shouldReceive( 'get_currency' )->andReturn( $currency );
		$order->shouldReceive( 'get_total' )->andReturn( $total );
		$order->shouldReceive( 'save' )->zeroOrMoreTimes()->byDefault();
		$this->stored ??= $order;
		return $order;
	}

	private function api( array $payment, $replacement = null ): \Mockery\MockInterface {
		$api = \Mockery::mock( Api::class );
		$api->shouldReceive( 'set_order_id' )->with( self::ORDER_ID );
		$api->shouldReceive( 'get_payment' )->once()->with( self::REFERENCE )->andReturnUsing( function () use ( $payment, $replacement ) {
			if ( null !== $replacement ) {
				$this->stored = $replacement;
			}
			return $payment;
		} );
		return $api;
	}

	/**
	 * Auto Capture defaults to off, so a matching payment completes without a capture call.
	 */
	private function use_gateway( $api, string $auto_capture = 'no' ): Gateway {
		$gateway = new Gateway();
		$gateway->update_option( 'auto_capture', $auto_capture );
		$ref = new \ReflectionProperty( Gateway::class, 'api' );
		$ref->setAccessible( true );
		$ref->setValue( $gateway, $api );

		$wc = new class( $gateway ) {
			private $gateway;

			public function __construct( $gateway ) {
				$this->gateway = $gateway;
			}

			public function payment_gateways() {
				return new class( $this->gateway ) {
					private $gateway;

					public function __construct( $gateway ) {
						$this->gateway = $gateway;
					}

					public function payment_gateways() {
						return array( 'wcpos_vipps' => $this->gateway );
					}
				};
			}
		};
		Functions\stubs( array( 'WC' => $wc ) );
		return $gateway;
	}
}
