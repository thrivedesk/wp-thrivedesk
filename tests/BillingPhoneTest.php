<?php

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;
use ThriveDesk\Plugins\WooCommerce;

class BillingPhoneTest extends TD_Ajax_TestCase {

	const TOKEN = 'wc-shared-secret';
	const BUYER = 'buyer@example.com';
	const PHONE = '+8801712345678';

	const NOT_FOUND = array( 'message' => 'Customer not found.' );

	public static function set_up_before_class() {
		parent::set_up_before_class();

		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
	}

	public function set_up() {
		parent::set_up();

		$connected = array( 'api_token' => self::TOKEN, 'connected' => true );

		update_option( 'thrivedesk_options', array( 'woocommerce' => $connected, 'edd' => $connected ) );

		$this->reset_customer();
	}

	public function tear_down() {
		$this->reset_customer();

		parent::tear_down();
	}

	private function reset_customer() {
		$plugin = WooCommerce::instance();

		foreach ( array( 'customer' => null, 'orders' => array(), 'isCalled' => false ) as $name => $value ) {
			$property = new \ReflectionProperty( $plugin, $name );
			$property->setAccessible( true );
			$property->setValue( $plugin, $value );
		}
	}

	private function store_orders_in( string $hpos ) {
		add_filter(
			'pre_option_woocommerce_custom_orders_table_enabled',
			static function () use ( $hpos ) {
				return $hpos;
			}
		);
	}

	public static function order_storages(): array {
		return array(
			'HPOS on'  => array( 'yes' ),
			'HPOS off' => array( 'no' ),
		);
	}

	private function make_order( string $phone, string $country = 'BD', string $email = self::BUYER, string $date = 'now' ): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_email( $email );
		$order->set_billing_phone( $phone );
		$order->set_billing_country( $country );
		$order->set_date_created( strtotime( $date ) );
		$order->set_total( '10' );
		$order->set_status( 'completed' );
		$order->save();

		return $order;
	}

	private function dispatch( array $contract ): array {
		$this->reset_customer();

		$payload = $contract + array( 'listener' => 'thrivedesk', 'plugin' => 'woocommerce' );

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

	private function ask_by_phone( string $phone ): array {
		return $this->dispatch( array( 'email' => '', 'extra' => array( 'phone' => $phone ) ) );
	}

	private function order_ids( array $body ): array {
		return array_map( 'strval', array_column( $body['data']['orders'] ?? array(), 'order_id' ) );
	}

	public static function phones(): array {
		return array(
			'national with a trunk zero'         => array( '01712-345678', 'BD', '+8801712345678' ),
			'national without a trunk zero'      => array( '1712345678', 'BD', '+8801712345678' ),
			'ten digits in the US'               => array( '(555) 010-3001', 'US', '+15550103001' ),
			'eleven digits in the US'            => array( '1 555.010.3001', 'US', '+15550103001' ),
			'ten digits in Puerto Rico'          => array( '787 555 0100', 'PR', '+17875550100' ),
			'international with 00'              => array( '0044 7700 900123', 'US', '+447700900123' ),
			'international with a plus'          => array( '+44 7700/900123', 'US', '+447700900123' ),
			'international without a country'    => array( '+447700900123', '', '+447700900123' ),
			'Italy keeps the zero'               => array( '06 1234567', 'IT', '+39061234567' ),
			'San Marino keeps the zero'          => array( '0549 882914', 'SM', '+3780549882914' ),
			'the Vatican keeps the zero'         => array( '06 69812345', 'VA', '+3790669812345' ),
			'Ivory Coast keeps the zero'         => array( '07 12 34 56 78', 'CI', '+2250712345678' ),
			'Congo keeps the zero'               => array( '06 123 4567', 'CG', '+242061234567' ),
			'Benin keeps the zero'               => array( '01 95 12 34 56', 'BJ', '+2290195123456' ),
			'Burkina Faso keeps the zero'        => array( '01 23 45 67', 'BF', '+22601234567' ),
			'Tajikistan keeps the zero'          => array( '01 712 3456', 'TJ', '+992017123456' ),
			'empty'                              => array( '', 'US', null ),
			'only separators'                    => array( ' - ', 'US', null ),
			'only a plus'                        => array( '+', 'US', null ),
			'only zeros'                         => array( '00', 'US', null ),
			'not a number'                       => array( 'n/a', 'US', null ),
			'an extension'                       => array( '555-0100 ext 4', 'US', null ),
			'a plus inside'                      => array( '555+0103001', 'US', null ),
			'a trailing line break'              => array( "01712345678\n", 'BD', null ),
			'too short'                          => array( '12345', 'US', null ),
			'a US number without its area code'  => array( '555-0100', 'US', null ),
			'twelve US digits'                   => array( '155501030012', 'US', null ),
			'letters among the digits'           => array( '555010300x', 'US', null ),
			'eleven US digits not starting in 1' => array( '25550103001', 'US', null ),
			'a country code starting in zero'    => array( '+0123456789', 'US', null ),
			'too long'                           => array( '+1234567890123456', 'US', null ),
			'national without a country'         => array( '01712345678', '', null ),
			'a country without a calling code'   => array( '01712345678', 'AQ', null ),
		);
	}

	/**
	 * @dataProvider phones
	 */
	public function test_e164_cases( string $phone, string $country, ?string $expected ) {
		$this->assertSame( $expected, WooCommerce::e164( $phone, $country ) );
	}

	public function test_a_store_that_cannot_give_calling_codes_matches_no_national_number() {
		$countries      = WC()->countries;
		WC()->countries = new \stdClass();

		try {
			$national      = WooCommerce::e164( '01712345678', 'BD' );
			$international = WooCommerce::e164( self::PHONE, 'BD' );
		} finally {
			WC()->countries = $countries;
		}

		$this->assertNull( $national );
		$this->assertSame( self::PHONE, $international );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_a_phone_returns_only_the_orders_with_that_number( string $hpos ) {
		$this->store_orders_in( $hpos );
		$order = $this->make_order( '01712-345678' );
		$this->make_order( '01812-345679' );

		$body = $this->ask_by_phone( self::PHONE );

		$this->assertSame( 'Success', $body['message'] ?? null );
		$this->assertSame( array( 'orders' ), array_keys( $body['data'] ) );
		$this->assertSame( array( (string) $order->get_id() ), $this->order_ids( $body ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_a_phone_lists_the_ten_newest_orders( string $hpos ) {
		$this->store_orders_in( $hpos );

		$expected = array();
		foreach ( range( 1, 11 ) as $days ) {
			$expected[] = (string) $this->make_order( self::PHONE, 'BD', self::BUYER, "-{$days} days" )->get_id();
		}

		$this->assertSame( array_slice( $expected, 0, 10 ), $this->order_ids( $this->ask_by_phone( self::PHONE ) ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_an_order_with_an_empty_phone_never_matches( string $hpos ) {
		$this->store_orders_in( $hpos );
		$order  = $this->make_order( '' );
		$plugin = WooCommerce::instance();

		$this->assertFalse( $plugin->order_has_phone( $order, '' ) );
		$this->assertFalse( $plugin->order_has_phone( $order, self::PHONE ) );
		$this->assertFalse( $plugin->order_has_phone( $this->make_order( self::PHONE ), '' ) );
		$this->assertSame( array(), $plugin->orders_by_phone( '' ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_the_same_last_digits_in_another_country_do_not_match( string $hpos ) {
		$this->store_orders_in( $hpos );
		$order = $this->make_order( '01712-345678', 'GB' );

		$this->assertSame( self::NOT_FOUND, $this->ask_by_phone( self::PHONE ) );
		$this->assertSame( array( (string) $order->get_id() ), $this->order_ids( $this->ask_by_phone( '+441712345678' ) ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_a_trashed_order_is_not_returned( string $hpos ) {
		$this->store_orders_in( $hpos );
		$this->make_order( self::PHONE )->delete( false );

		$this->assertSame( self::NOT_FOUND, $this->ask_by_phone( self::PHONE ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_a_number_no_order_ends_in_loads_no_order( string $hpos ) {
		$this->store_orders_in( $hpos );
		$this->make_order( self::PHONE );

		$loads = 0;
		add_filter(
			'woocommerce_order_query',
			static function ( $orders ) use ( &$loads ) {
				++$loads;

				return $orders;
			}
		);

		$this->assertSame( self::NOT_FOUND, $this->ask_by_phone( '+8801799999999' ) );
		$this->assertSame( 0, $loads );
	}

	private function record_order_query( array &$asked, array &$loaded ) {
		add_filter(
			'woocommerce_order_query',
			static function ( $orders, $args ) use ( &$asked, &$loaded ) {
				$asked = array_map( 'intval', $args['post__in'] ?? array() );

				foreach ( $orders as $order ) {
					$loaded[] = $order->get_id();
				}

				return $orders;
			},
			10,
			2
		);
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_only_orders_ending_in_the_number_are_loaded( string $hpos ) {
		$this->store_orders_in( $hpos );
		$match         = $this->make_order( self::PHONE );
		$other_country = $this->make_order( '01712-345678', 'GB' );
		$ships_to_it   = $this->make_order( '01812-345679' );
		$ships_to_it->set_shipping_phone( self::PHONE );
		$ships_to_it->save();
		$this->make_order( '01812-345679' );

		$asked  = array();
		$loaded = array();
		$this->record_order_query( $asked, $loaded );

		$body = $this->ask_by_phone( self::PHONE );

		$this->assertSame( 'yes' === $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
		$this->assertEqualSets( array( $match->get_id(), $other_country->get_id() ), $loaded );
		$this->assertSame( array( (string) $match->get_id() ), $this->order_ids( $body ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_only_the_fifty_newest_candidates_are_loaded( string $hpos ) {
		$this->store_orders_in( $hpos );

		$order_ids = array();
		foreach ( range( 1, 51 ) as $ignored ) {
			$order_ids[] = $this->make_order( self::PHONE )->get_id();
		}

		$asked  = array();
		$loaded = array();
		$this->record_order_query( $asked, $loaded );

		$this->ask_by_phone( self::PHONE );

		$this->assertEqualSets( array_slice( $order_ids, 1 ), $asked );
		$this->assertEqualSets( $asked, $loaded );
	}

	private function count_phone_searches( int &$searches ) {
		add_filter(
			'query',
			static function ( $query ) use ( &$searches ) {
				$searches += false === strpos( $query, 'REGEXP' ) ? 0 : 1;

				return $query;
			}
		);
	}

	private function add_stale_phone( \WC_Order $order, string $hpos ) {
		global $wpdb;

		if ( 'yes' === $hpos ) {
			add_post_meta( $order->get_id(), '_billing_phone', self::PHONE );

			return;
		}

		$wpdb->insert(
			$wpdb->prefix . 'wc_order_addresses',
			array(
				'order_id'     => $order->get_id(),
				'address_type' => 'billing',
				'country'      => 'BD',
				'phone'        => self::PHONE,
			)
		);
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_only_the_storage_in_use_is_searched( string $hpos ) {
		$this->store_orders_in( $hpos );
		$this->add_stale_phone( $this->make_order( '01812-345679' ), $hpos );

		$asked    = array();
		$loaded   = array();
		$searches = 0;
		$this->record_order_query( $asked, $loaded );
		$this->count_phone_searches( $searches );

		$this->assertSame( self::NOT_FOUND, $this->ask_by_phone( self::PHONE ) );
		$this->assertSame( array(), $loaded );
		$this->assertSame( 1, $searches );
	}

	public function test_without_order_tables_the_search_never_walks_all_order_details_in_order() {
		global $wpdb;

		$this->store_orders_in( 'no' );
		$order  = $this->make_order( self::PHONE );
		$search = '';
		add_filter(
			'query',
			static function ( $query ) use ( &$search ) {
				$search = false === strpos( $query, 'REGEXP' ) ? $search : $query;

				return $query;
			}
		);

		$this->assertSame( array( (string) $order->get_id() ), $this->order_ids( $this->ask_by_phone( self::PHONE ) ) );

		$offered_the_walk = str_replace( $wpdb->postmeta, "{$wpdb->postmeta} FORCE INDEX (post_id)", $search );
		$this->assertNull( $wpdb->get_row( "EXPLAIN {$offered_the_walk}" )->key );
	}

	public static function malformed_extras(): array {
		return array(
			'letters'               => array( array( 'phone' => 'n/a' ) ),
			'national'              => array( array( 'phone' => '01712345678' ) ),
			'no plus'               => array( array( 'phone' => '8801712345678' ) ),
			'last digits only'      => array( array( 'phone' => '2345678' ) ),
			'a trailing line break' => array( array( 'phone' => self::PHONE . "\n" ) ),
			'an array'              => array( array( 'phone' => array( self::PHONE ) ) ),
			'extra is not an array' => array( self::PHONE ),
		);
	}

	/**
	 * @dataProvider malformed_extras
	 */
	public function test_a_malformed_or_array_phone_is_customer_not_found( $extra ) {
		$this->make_order( self::PHONE );

		$searches = 0;
		$this->count_phone_searches( $searches );

		$this->assertSame( self::NOT_FOUND, $this->dispatch( array( 'email' => '', 'extra' => $extra ) ) );
		$this->assertSame( 0, $searches );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_no_email_and_no_phone_returns_no_order( string $hpos ) {
		$this->store_orders_in( $hpos );
		$this->make_order( self::PHONE );

		$this->assertSame( self::NOT_FOUND, $this->dispatch( array( 'email' => '' ) ) );
		$this->assertSame( self::NOT_FOUND, $this->dispatch( array() ) );
		$this->assertSame( self::NOT_FOUND, $this->ask_by_phone( '' ) );
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_an_email_request_ignores_the_phone( string $hpos ) {
		$this->store_orders_in( $hpos );
		$own = $this->make_order( '01812-345679' );
		$this->make_order( self::PHONE, 'BD', 'someone@example.com' );

		$body   = $this->dispatch( array( 'email' => self::BUYER ) );
		$before = $this->_last_response;

		$this->dispatch( array( 'email' => self::BUYER, 'extra' => array( 'phone' => self::PHONE ) ) );

		$this->assertSame( array( (string) $own->get_id() ), $this->order_ids( $body ) );
		$this->assertSame( $before, $this->_last_response );
	}

	public function test_an_unusable_email_is_not_replaced_by_the_phone() {
		$this->make_order( self::PHONE );

		$body = $this->dispatch( array( 'email' => 'not-an-email', 'extra' => array( 'phone' => self::PHONE ) ) );

		$this->assertSame( self::NOT_FOUND, $body );
	}

	public function test_a_store_plugin_without_phone_search_answers_as_before() {
		$contract = array( 'plugin' => 'edd', 'email' => '' );

		$this->assertSame( self::NOT_FOUND, $this->dispatch( $contract ) );
		$this->assertSame( self::NOT_FOUND, $this->dispatch( $contract + array( 'extra' => array( 'phone' => self::PHONE ) ) ) );
	}
}
