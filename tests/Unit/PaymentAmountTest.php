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

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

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
		) );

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

	private function order( float $total ): \Mockery\MockInterface {
		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( self::ORDER_ID );
		$order->shouldReceive( 'get_order_key' )->andReturn( self::ORDER_KEY );
		$order->shouldReceive( 'get_meta' )->with( '_wcpos_vipps_reference' )->andReturn( self::REFERENCE );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'get_currency' )->andReturn( 'NOK' );
		$order->shouldReceive( 'get_total' )->andReturn( $total );
		$order->shouldReceive( 'save' )->zeroOrMoreTimes();
		Functions\expect( 'wc_get_order' )->twice()->with( self::ORDER_ID )->andReturn( $order );
		return $order;
	}

	private function api( array $payment ): \Mockery\MockInterface {
		$api = \Mockery::mock( Api::class );
		$api->shouldReceive( 'set_order_id' )->with( self::ORDER_ID );
		$api->shouldReceive( 'get_payment' )->once()->with( self::REFERENCE )->andReturn( $payment );
		return $api;
	}

	/**
	 * Auto Capture off, so a matching payment completes without a capture call.
	 */
	private function use_gateway( $api ): void {
		$gateway = new Gateway();
		$gateway->update_option( 'auto_capture', 'no' );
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
	}
}
