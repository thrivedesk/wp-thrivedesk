<?php
/**
 * What the inbox is told about a customer's spending and about the store's
 * products. WooCommerce answers a query with ten rows unless asked for more,
 * and both were built on that default.
 *
 * @package ThriveDesk\Tests
 */

use ThriveDesk\Plugins\WooCommerce;

class WooCommerceTotalsTest extends TD_Ajax_TestCase {

	const BUYER = 'buyer@example.com';

	private function plugin(): WooCommerce {
		$plugin                 = ( new \ReflectionClass( WooCommerce::class ) )->newInstanceWithoutConstructor();
		$plugin->customer_email = self::BUYER;

		return $plugin;
	}

	private function make_orders( int $count, string $status, string $email = self::BUYER, string $date = 'now' ) {
		for ( $i = 0; $i < $count; $i++ ) {
			$order = wc_create_order();
			$order->set_billing_email( $email );
			$order->set_total( '10' );
			$order->set_date_created( strtotime( $date ) );
			$order->set_status( $status );
			$order->save();
		}
	}

	private function amount( float $amount ): string {
		return get_woocommerce_currency_symbol() . $amount;
	}

	public function test_the_totals_cover_every_completed_order() {
		$this->make_orders( 9, 'completed', self::BUYER, '-2 years' );
		$this->make_orders( 12, 'completed' );

		$data = $this->plugin()->prepare_data();

		$this->assertSame( $this->amount( 210 ), $data['lifetime_order'] );
		$this->assertSame( $this->amount( 120 ), $data['this_year_order'] );
		$this->assertSame( $this->amount( 10 ), $data['avg_order'] );
	}

	/**
	 * Every listed order carries its products, licences and tracking, so the
	 * list stays as short as it was.
	 */
	public function test_the_order_list_stays_at_the_last_ten() {
		$this->make_orders( 12, 'completed' );

		$this->assertCount( 10, $this->plugin()->prepare_data()['orders'] );
	}

	/**
	 * @dataProvider orders_that_do_not_count
	 */
	public function test_only_the_customers_own_completed_orders_count( string $status, string $email ) {
		$this->make_orders( 11, 'completed' );
		$this->make_orders( 1, $status, $email );

		$this->assertSame( $this->amount( 110 ), $this->plugin()->prepare_data()['lifetime_order'] );
	}

	public function orders_that_do_not_count(): array {
		return array(
			'refunded'           => array( 'refunded', self::BUYER ),
			'not completed yet'  => array( 'processing', self::BUYER ),
			'another customer\'s' => array( 'completed', 'someone@example.com' ),
		);
	}

	public function test_a_customer_without_orders_has_no_totals() {
		$data = $this->plugin()->prepare_data();

		$this->assertSame( $this->amount( 0 ), $data['lifetime_order'] );
		$this->assertSame( $this->amount( 0 ), $data['avg_order'] );
		$this->assertSame( array(), $data['orders'] );
	}

	private function product_list(): array {
		$body = $this->capture_json(
			static function () {
				\ThriveDesk\Api::instance()->get_woocommerce_product_list();
			}
		);

		return array_column( $body['data'], 'title' );
	}

	public function test_the_product_list_does_not_stop_at_ten() {
		foreach ( range( 1, 12 ) as $number ) {
			$product = new \WC_Product_Simple();
			$product->set_name( "Product $number" );
			$product->set_regular_price( '5' );
			$product->save();
		}

		$draft = new \WC_Product_Simple();
		$draft->set_name( 'Draft' );
		$draft->set_status( 'draft' );
		$draft->save();

		$titles = $this->product_list();

		$this->assertCount( 12, $titles );
		$this->assertContains( 'Product 1', $titles );
		$this->assertNotContains( 'Draft', $titles );
	}
}
