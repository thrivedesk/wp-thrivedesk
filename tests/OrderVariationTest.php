<?php
/**
 * The inbox is given a variation's own id for an order line, and sends that id
 * back to change the quantity or remove the line. Both actions compared it with
 * the parent product's id, matched nothing, and still answered Success.
 *
 * @package ThriveDesk\Tests
 */

class OrderVariationTest extends TD_Ajax_TestCase {

	const TOKEN = 'wc-shared-secret';

	const OWNER = 'owner@example.com';

	/** @var \WC_Order */
	private $order;

	public function set_up() {
		parent::set_up();
		update_option(
			'thrivedesk_options',
			array( 'woocommerce' => array( 'api_token' => self::TOKEN, 'connected' => true ) )
		);

		$this->reset_customer();

		$shirt = new \WC_Product_Variable();
		$shirt->set_name( 'Shirt' );
		$shirt->save();

		$mug = new \WC_Product_Simple();
		$mug->set_name( 'Mug' );
		$mug->set_regular_price( '5' );
		$mug->save();

		$this->order = wc_create_order();
		$this->order->set_billing_email( self::OWNER );

		foreach ( array( 'S' => '20', 'L' => '30' ) as $size => $price ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $shirt->get_id() );
			$variation->set_name( "Shirt $size" );
			$variation->set_regular_price( $price );
			$variation->save();

			$this->order->add_product( $variation, 1 );
		}

		$this->order->add_product( $mug, 1 );
		$this->order->calculate_totals();
	}

	public function tear_down() {
		$this->reset_customer();

		parent::tear_down();
	}

	/**
	 * The integration is a singleton that remembers the customer it answered
	 * for, which outside a test only ever lives for one request.
	 */
	private function reset_customer() {
		$plugin = \ThriveDesk\Plugins\WooCommerce::instance();

		foreach ( array( 'customer' => null, 'orders' => array(), 'isCalled' => false ) as $name => $value ) {
			$property = new \ReflectionProperty( $plugin, $name );
			$property->setAccessible( true );
			$property->setValue( $plugin, $value );
		}
	}

	private function dispatch( array $contract ): array {
		$payload = array( 'listener' => 'thrivedesk', 'plugin' => 'woocommerce' ) + $contract + array( 'email' => self::OWNER );

		$_GET                           = $payload;
		$_POST                          = array();
		$_REQUEST                       = $payload;
		$_SERVER['HTTP_X_TD_SIGNATURE'] = td_test_sign_payload( $payload, self::TOKEN );

		return $this->capture_json(
			function () {
				\ThriveDesk\Api::instance()->api_listener();
			}
		);
	}

	/**
	 * The ids of the order's lines, as the inbox is told them.
	 */
	private function ids_in_the_inbox(): array {
		return array_column( $this->dispatch( array() )['data']['orders'][0]['downloads'], 'product_id' );
	}

	private function lines(): array {
		$lines = array();

		foreach ( wc_get_order( $this->order->get_id() )->get_items() as $item ) {
			$lines[] = $item->get_quantity() . ' at ' . (float) $item->get_total();
		}

		return $lines;
	}

	private function order_total(): float {
		return (float) wc_get_order( $this->order->get_id() )->get_total();
	}

	/**
	 * @dataProvider order_lines
	 */
	public function test_a_new_quantity_reaches_the_line_it_was_set_on( int $line, array $expected, float $total ) {
		$body = $this->dispatch(
			array(
				'action'   => 'woocommerce_order_quantity_update',
				'order_id' => (string) $this->order->get_id(),
				'item_id'  => (string) $this->ids_in_the_inbox()[ $line ],
				'quantity' => '3',
			)
		);

		$this->assertSame( 'Success', $body['message'] ?? null );
		$this->assertSame( $expected, $this->lines() );
		$this->assertEqualsWithDelta( $total, $this->order_total(), 0.01 );
	}

	public function order_lines(): array {
		return array(
			'a variation'       => array( 0, array( '3 at 60', '1 at 30', '1 at 5' ), 95.0 ),
			'its sibling'       => array( 1, array( '1 at 20', '3 at 90', '1 at 5' ), 115.0 ),
			'an ordinary product' => array( 2, array( '1 at 20', '1 at 30', '3 at 15' ), 65.0 ),
		);
	}

	/**
	 * @dataProvider removed_lines
	 */
	public function test_only_the_removed_line_leaves_the_order( int $line, array $expected, float $total ) {
		$body = $this->dispatch(
			array(
				'action'   => 'remove_item_from_woocommerce_order',
				'order_id' => (string) $this->order->get_id(),
				'item'     => (string) $this->ids_in_the_inbox()[ $line ],
			)
		);

		$this->assertSame( 'Success', $body['message'] ?? null );
		$this->assertSame( $expected, $this->lines() );
		$this->assertEqualsWithDelta( $total, $this->order_total(), 0.01 );
	}

	public function removed_lines(): array {
		return array(
			'a variation'         => array( 0, array( '1 at 30', '1 at 5' ), 35.0 ),
			'its sibling'         => array( 1, array( '1 at 20', '1 at 5' ), 25.0 ),
			'an ordinary product' => array( 2, array( '1 at 20', '1 at 30' ), 50.0 ),
		);
	}
}
