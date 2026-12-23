<?php
/**
 * The ticket list as a customer meets it: links that stay on the page it is
 * shown on, and an empty list that means there are no tickets.
 *
 * @package ThriveDesk\Tests
 */

use ThriveDesk\Services\PortalService;

class PortalTicketListTest extends WP_UnitTestCase {

	/** @var string */
	private $request_uri;

	public function set_up() {
		parent::set_up();

		$this->request_uri = $_SERVER['REQUEST_URI'] ?? '';

		update_option( 'td_helpdesk_settings', [ 'td_helpdesk_api_key' => 'KEY-A' ] );
		update_option( 'td_helpdesk_verified', true );
		set_transient( PortalService::PORTAL_ACCESS_TRANSIENT, 'yes', 300 );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
	}

	public function tear_down() {
		$_SERVER['REQUEST_URI'] = $this->request_uri;

		remove_all_filters( 'pre_http_request' );
		delete_transient( PortalService::PORTAL_ACCESS_TRANSIENT );
		delete_option( 'td_helpdesk_settings' );
		delete_option( 'td_helpdesk_verified' );

		parent::tear_down();
	}

	/**
	 * @param array|WP_Error $response What ThriveDesk answers the list with.
	 */
	private function render( $response, string $uri = '/support/' ): string {
		add_filter( 'pre_http_request', static fn() => $response );

		$page            = self::factory()->post->create_and_get( [ 'post_type' => 'page', 'post_name' => 'my-account' ] );
		$GLOBALS['post'] = $page;
		setup_postdata( $page );

		$_SERVER['REQUEST_URI'] = $uri;

		ob_start();
		include THRIVEDESK_DIR . '/includes/views/shortcode/conversations.php';

		return (string) ob_get_clean();
	}

	private function answer( int $status, array $body ): array {
		return [
			'response' => [ 'code' => $status ],
			'body'     => wp_json_encode( $body ),
		];
	}

	private function tickets(): array {
		return $this->answer(
			200,
			[
				'data' => [ [ 'id' => 'c1', 'ticket_id' => 7, 'subject' => 'Hello', 'status' => 'Active', 'updated_at' => '2026-12-01 10:00:00' ] ],
				'meta' => [
					'links' => [
						[ 'url' => null, 'label' => '&laquo; Previous', 'active' => false ],
						[ 'url' => 'https://api.example/v1/customer/conversations?page=1', 'label' => '1', 'active' => true ],
						[ 'url' => 'https://api.example/v1/customer/conversations?page=2', 'label' => '2', 'active' => false ],
					],
				],
			]
		);
	}

	/**
	 * @dataProvider portal_addresses
	 */
	public function test_the_links_stay_on_the_page_the_list_is_shown_on( string $uri, string $second_page, string $all ) {
		$html = $this->render( $this->tickets(), $uri );

		$this->assertStringContainsString( 'href="' . esc_url( $second_page ) . '" aria-label="2"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $all ) . '" class="is-active"', $html );
	}

	public function portal_addresses(): array {
		return [
			'a page of its own'      => [ '/support/', '/support/?cv_page=2', '/support/' ],
			'the WooCommerce tab'    => [ '/my-account/td-support/', '/my-account/td-support/?cv_page=2', '/my-account/td-support/' ],
			'plain permalinks'       => [ '/?page_id=17', '/?page_id=17&cv_page=2', '/?page_id=17' ],
			'coming from page three' => [ '/support/?cv_page=3', '/support/?cv_page=2', '/support/' ],
		];
	}

	/**
	 * @dataProvider failures
	 *
	 * @param array|WP_Error $response What ThriveDesk answers with.
	 */
	public function test_a_list_that_could_not_be_loaded_is_not_shown_as_empty( $response ) {
		$html = $this->render( $response );

		$this->assertStringNotContainsString( 'No tickets yet', $html );
		$this->assertStringContainsString( 'Your tickets could not be loaded', $html );
	}

	public function failures(): array {
		return [
			'unreachable'  => [ new WP_Error( 'http_request_failed', 'down' ) ],
			'server error' => [ $this->answer( 500, [ 'message' => 'Server Error' ] ) ],
			'refused key'  => [ $this->answer( 401, [ 'message' => 'Unauthenticated' ] ) ],
		];
	}

	/**
	 * ThriveDesk answers 404 for an email it has never heard from, which is
	 * every customer who has not opened a ticket yet.
	 *
	 * @dataProvider customers_without_tickets
	 */
	public function test_a_customer_with_no_tickets_is_told_so( int $status, array $body ) {
		$html = $this->render( $this->answer( $status, $body ) );

		$this->assertStringContainsString( 'No tickets yet', $html );
		$this->assertStringNotContainsString( 'could not be loaded', $html );
	}

	public function customers_without_tickets(): array {
		return [
			'never wrote in' => [ 404, [ 'message' => 'Customer not found' ] ],
			'none left'      => [ 200, [ 'data' => [] ] ],
		];
	}
}
