<?php

namespace WCPOS\WooCommercePOS\Vipps\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\Vipps\Gateway;

/**
 * The pay page script data (which carries the order token) is printed only for a
 * request that carries the order's own key.
 */
class GatewayPayPageDataTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const ORDER_ID  = 42;
	private const ORDER_KEY = 'wc_order_RightKey123';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\stubs( array(
			'__'           => function ( $text ) { return $text; },
			'add_action'   => null,
			'absint'       => function ( $v ) { return abs( intval( $v ) ); },
			'admin_url'    => function ( $path = '' ) { return 'http://example.com/wp-admin/' . $path; },
			'wp_unslash'   => function ( $v ) { return $v; },
			'wc_clean'     => function ( $v ) { return is_array( $v ) ? $v : trim( strip_tags( (string) $v ) ); },
			'wp_salt'      => 'salt',
			'wp_hash'      => function ( $data ) { return md5( $data ); },
			'get_option'   => function () { return array(); },
		) );

		$order = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( self::ORDER_ID );
		$order->shouldReceive( 'get_order_key' )->andReturn( self::ORDER_KEY );
		Functions\stubs( array(
			'wc_get_order' => function ( $id ) use ( $order ) {
				return self::ORDER_ID === (int) $id ? $order : false;
			},
		) );

		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'order-pay' => (string) self::ORDER_ID ) );
		unset( $_GET['key'] );
	}

	protected function tearDown(): void {
		unset( $_GET['key'], $GLOBALS['wp'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_keys(): array {
		return array(
			'no key'           => array( null ),
			'empty key'        => array( '' ),
			'another key'      => array( 'wc_order_WrongKey999' ),
			'key prefix only'  => array( 'wc_order_RightKey12' ),
			'key as an array'  => array( array( self::ORDER_KEY ) ),
		);
	}

	/**
	 * @dataProvider bad_keys
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_keys' )]
	public function test_script_data_is_not_printed_without_the_order_key( $key ): void {
		if ( null !== $key ) {
			$_GET['key'] = $key;
		}

		Functions\expect( 'wp_localize_script' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\stubs( array( 'wp_enqueue_style' => null ) );

		( new Gateway() )->enqueue_payment_scripts();
	}

	public function test_script_data_is_not_printed_for_an_unknown_order(): void {
		$GLOBALS['wp']->query_vars['order-pay'] = '999';
		$_GET['key']                            = self::ORDER_KEY;

		Functions\expect( 'wp_localize_script' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\stubs( array( 'wp_enqueue_style' => null ) );

		( new Gateway() )->enqueue_payment_scripts();
	}

	public function test_a_refund_id_on_the_pay_page_prints_nothing(): void {
		$refund = \Mockery::mock( 'WC_Order_Refund' );
		$refund->shouldReceive( 'get_id' )->andReturn( 43 );
		Functions\stubs( array( 'wc_get_order' => $refund ) );
		$GLOBALS['wp']->query_vars['order-pay'] = '43';
		$_GET['key']                            = 'x';

		Functions\expect( 'wp_localize_script' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\stubs( array( 'wp_enqueue_style' => null ) );

		( new Gateway() )->enqueue_payment_scripts();
	}

	public function test_the_key_is_cleaned_the_way_woocommerce_cleans_it(): void {
		$_GET['key'] = ' ' . self::ORDER_KEY . ' ';

		Functions\stubs( array( 'wp_enqueue_style' => null ) );
		Functions\expect( 'wp_enqueue_script' )->once();
		Functions\expect( 'wp_localize_script' )->once();

		( new Gateway() )->enqueue_payment_scripts();
	}

	public function test_script_data_with_token_is_printed_with_the_order_key(): void {
		$_GET['key'] = self::ORDER_KEY;

		Functions\stubs( array( 'wp_enqueue_style' => null ) );
		Functions\expect( 'wp_enqueue_script' )->once();
		Functions\expect( 'wp_localize_script' )
			->once()
			->with( 'wcpos-vipps-payment', 'wcposVippsData', \Mockery::on( function ( $data ) {
				return self::ORDER_ID === (int) $data['orderId'] && is_string( $data['token'] ) && '' !== $data['token'];
			} ) );

		( new Gateway() )->enqueue_payment_scripts();
	}
}
