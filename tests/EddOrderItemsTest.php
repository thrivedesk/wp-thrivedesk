<?php
/**
 * Products on an Easy Digital Downloads order, for the inbox's customer panel.
 *
 * One order for a product that had since been deleted used to fail the whole
 * panel, orders for other products included.
 *
 * @package ThriveDesk\Tests
 */

use ThriveDesk\Plugins\EDD;

require_once __DIR__ . '/stubs/edd-functions.php';

class EddOrderItemsTest extends WP_UnitTestCase {

	private function titles( array $cart ): array {
		$order = (object) array(
			'number'       => '1',
			'cart_details' => $cart,
			'downloads'    => array_map(
				static function ( $item ) {
					return array( 'id' => $item['id'], 'options' => array( 'price_id' => null ) );
				},
				$cart
			),
		);

		$get_order_items = new \ReflectionMethod( EDD::class, 'get_order_items' );
		$get_order_items->setAccessible( true );

		return array_column( $get_order_items->invoke( EDD::instance(), $order ), 'title' );
	}

	private function make_product( string $title ): int {
		return self::factory()->post->create( array( 'post_title' => $title ) );
	}

	public function test_a_deleted_product_keeps_the_name_it_was_sold_under() {
		$sold    = $this->make_product( 'Renamed since' );
		$deleted = $this->make_product( 'Plugin X' );
		wp_delete_post( $deleted, true );

		$this->assertSame(
			array( 'Plugin X', 'Renamed since' ),
			$this->titles(
				array(
					array( 'id' => $deleted, 'name' => 'Plugin X' ),
					array( 'id' => $sold, 'name' => 'Old name' ),
				)
			)
		);
	}

	public function test_a_deleted_product_the_order_has_no_name_for_is_listed_without_one() {
		$this->assertSame( array( '' ), $this->titles( array( array( 'id' => 999999 ) ) ) );
	}
}
