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
 * Stored order meta is never enough to complete an order: Vipps is asked, and the
 * payment reference must be one this plugin created for this order.
 */
class StoredStateTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const ORDER_ID  = 42;
	private const ORDER_KEY = 'wc_order_TestKey42';
	private const REFERENCE = 'wcpos-42-1700000000';
	private const PAY_URL   = 'http://example.com/checkout/order-pay/42/';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\stubs( array(
			'__'                  => function ( $text ) { return $text; },
			'add_action'          => null,
			'apply_filters'       => true,
			'absint'              => function ( $v ) { return abs( intval( $v ) ); },
			'sanitize_text_field' => function ( $v ) { return trim( strip_tags( $v ) ); },
			'wp_salt'             => 'fixed_salt_for_testing',
			'wp_hash'             => 'md5',
			'get_transient'       => false,
			'set_transient'       => null,
			'delete_transient'    => null,
			'get_option'          => function () { return array(); },
			'add_option'          => true,
			'delete_option'       => null,
			'wp_generate_uuid4'   => 'test-uuid-1234',
			'wc_add_notice'       => null,
			'wp_cache_flush_runtime' => true,
			'wp_cache_supports'      => true,
			'wp_cache_delete'        => true,
		) );

		$mock_logger = \Mockery::mock();
		$mock_logger->shouldReceive( 'info', 'error' )->zeroOrMoreTimes();
		Functions\stubs( array( 'wc_get_logger' => $mock_logger ) );
	}

	protected function tearDown(): void {
		$_POST = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function payment( string $state = 'AUTHORIZED', int $value = 10000 ): array {
		return array(
			'state'     => $state,
			'amount'    => array( 'currency' => 'NOK', 'value' => $value ),
			'aggregate' => array( 'authorizedAmount' => array( 'currency' => 'NOK', 'value' => $value ) ),
		);
	}

	private function order( string $status, string $reference ): \Mockery\MockInterface {
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( self::ORDER_ID );
		$order->shouldReceive( 'get_order_key' )->andReturn( self::ORDER_KEY );
		$order->shouldReceive( 'get_meta' )->with( '_wcpos_vipps_status' )->andReturn( $status );
		$order->shouldReceive( 'get_meta' )->with( '_wcpos_vipps_reference' )->andReturn( $reference );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'get_currency' )->andReturn( 'NOK' );
		$order->shouldReceive( 'get_total' )->andReturn( 100.00 );
		$order->shouldReceive( 'get_checkout_payment_url' )->andReturn( self::PAY_URL );
		$order->shouldReceive( 'update_meta_data' )->byDefault();
		$order->shouldReceive( 'save' )->byDefault();
		return $order;
	}

	private function gateway( $api ): Gateway {
		$gateway = new Gateway();
		$gateway->update_option( 'auto_capture', 'no' );
		$ref = new \ReflectionProperty( Gateway::class, 'api' );
		$ref->setAccessible( true );
		$ref->setValue( $gateway, $api );
		return $gateway;
	}

	// ---------------------------------------------------------------
	// process_payment
	// ---------------------------------------------------------------

	/**
	 * @return array<string, array{0: ?array}>
	 */
	public static function lookups_that_do_not_confirm(): array {
		return array(
			'Vipps says created'     => array( self::payment( 'CREATED' ) ),
			'Vipps says aborted'     => array( self::payment( 'ABORTED' ) ),
			'Vipps lookup failed'    => array( null ),
			'amount does not match'  => array( self::payment( 'AUTHORIZED', 5000 ) ),
		);
	}

	/**
	 * @dataProvider lookups_that_do_not_confirm
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'lookups_that_do_not_confirm' )]
	public function test_process_payment_does_not_complete_on_stored_state_vipps_does_not_confirm( ?array $lookup ): void {
		foreach ( array( 'AUTHORIZED', 'CAPTURED' ) as $stored ) {
			$order = $this->order( $stored, self::REFERENCE );
			$order->shouldReceive( 'payment_complete' )->never();
			Functions\expect( 'wc_get_order' )->once()->with( self::ORDER_ID )->andReturn( $order );

			$api = \Mockery::mock( Api::class );
			$api->shouldReceive( 'set_order_id' )->with( self::ORDER_ID );
			$api->shouldReceive( 'get_payment' )->once()->with( self::REFERENCE )->andReturn( $lookup );
			$api->shouldReceive( 'capture_payment' )->never();

			$result = $this->gateway( $api )->process_payment( self::ORDER_ID );

			$this->assertNotSame( 'http://example.com/thank-you/', $result['redirect'] ?? null, $stored );
		}
	}

	public function test_process_payment_does_not_complete_with_a_reference_made_for_another_order(): void {
		foreach ( array( 'wcpos-7-1700000000', 'wcpos-420-1700000000', 'ref-123' ) as $reference ) {
			$order = $this->order( 'CAPTURED', $reference );
			$order->shouldReceive( 'payment_complete' )->never();
			Functions\expect( 'wc_get_order' )->once()->with( self::ORDER_ID )->andReturn( $order );

			$api = \Mockery::mock( Api::class );
			$api->shouldReceive( 'set_order_id' );
			$api->shouldReceive( 'get_payment' )->andReturn( self::payment() );
			$api->shouldReceive( 'capture_payment' )->never();

			$result = $this->gateway( $api )->process_payment( self::ORDER_ID );

			$this->assertNotSame( 'http://example.com/thank-you/', $result['redirect'] ?? null, $reference );
		}
	}

	public function test_process_payment_completes_when_vipps_confirms_the_stored_state(): void {
		$order = $this->order( 'AUTHORIZED', self::REFERENCE );
		$order->shouldReceive( 'payment_complete' )->once()->with( self::REFERENCE )->andReturn( true );
		$order->shouldReceive( 'add_order_note' )->once();
		Functions\expect( 'wc_get_order' )->twice()->with( self::ORDER_ID )->andReturn( $order );

		$api = \Mockery::mock( Api::class );
		$api->shouldReceive( 'set_order_id' )->with( self::ORDER_ID );
		$api->shouldReceive( 'get_payment' )->once()->with( self::REFERENCE )->andReturn( self::payment() );

		$result = $this->gateway( $api )->process_payment( self::ORDER_ID );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'http://example.com/thank-you/', $result['redirect'] );
	}

	// ---------------------------------------------------------------
	// ajax_check_status
	// ---------------------------------------------------------------

	public function test_check_status_does_not_complete_with_a_reference_made_for_another_order(): void {
		$_POST = array(
			'order_id' => (string) self::ORDER_ID,
			'token'    => substr( md5( 'wcpos_vipps_' . self::ORDER_ID . '|' . self::ORDER_KEY . 'fixed_salt_for_testing' ), 0, 10 ),
		);

		$order = $this->order( 'CREATED', 'wcpos-7-1700000000' );
		$order->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'update_meta_data' )->with( '_wcpos_vipps_status', \Mockery::any() )->never();
		Functions\expect( 'wc_get_order' )->twice()->with( self::ORDER_ID )->andReturn( $order );

		$api = \Mockery::mock( Api::class );
		$api->shouldReceive( 'set_order_id' );
		$api->shouldReceive( 'get_payment' )->never();
		$api->shouldReceive( 'capture_payment' )->never();
		$gateway = $this->gateway( $api );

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

		Functions\expect( 'wp_send_json_success' )->never();
		Functions\expect( 'wp_send_json_error' )->once();

		( new AjaxHandler() )->ajax_check_status();
	}
}
