<?php
/**
 * Connecting posts the verified key and then the assistant, and nothing else.
 *
 * The save handler reads whatever it is sent as the whole form, so reconnecting
 * a site that was already set up used to blank every other setting on it. What
 * belongs to the workspace goes when a different workspace is connected. What
 * describes this site never does.
 *
 * @package ThriveDesk\Tests
 */

class ReconnectKeepsSettingsTest extends TD_Ajax_TestCase {

	private const WORKSPACE = [
		'td_helpdesk_assistant_id' => 'assistant-1',
		'td_helpdesk_inbox_id'     => 'inbox-1',
		'td_knowledgebase_slug'    => 'help',
	];

	private const SITE = [
		'td_helpdesk_page_id'                => '17',
		'td_helpdesk_post_types'             => [ 'post' ],
		'td_helpdesk_search_required'        => 1,
		'td_helpdesk_business_hours'         => 1,
		'td_helpdesk_business_hours_profile' => 'profile-1',
		'td_helpdesk_post_sync'              => [ 'page' ],
		'td_user_account_pages'              => [ 'woocommerce' ],
		'td_assistant_route_list'            => [ 'http://example.org/pricing/' ],
	];

	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		update_option( 'td_helpdesk_settings', [ 'td_helpdesk_api_key' => 'KEY-A' ] + self::WORKSPACE + self::SITE );
		update_option( 'td_helpdesk_system_info', [ 'id' => 'org-1' ] );
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		delete_option( 'td_helpdesk_settings' );
		delete_option( 'td_helpdesk_system_info' );

		parent::tear_down();
	}

	private function post( string $method, array $data ): array {
		$_POST = $_REQUEST = [
			'nonce' => wp_create_nonce( 'thrivedesk-nonce' ),
			'data'  => $data,
		];

		return $this->capture_json(
			static function () use ( $method ) {
				\ThriveDesk\Conversations\Conversation::instance()->$method();
			}
		);
	}

	/**
	 * The two requests the connect button makes, in order.
	 */
	private function connect( string $key, string $workspace, string $assistant ): array {
		add_filter(
			'pre_http_request',
			static fn() => [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( [ 'company' => [ 'id' => $workspace ] ] ),
			]
		);

		$this->assertSame( 'success', $this->post( 'td_verify_helpdesk_api_key', [ 'td_helpdesk_api_key' => $key ] )['status'] ?? null );
		$this->assertSame( 'success', $this->post( 'td_save_helpdesk_form', [ 'td_helpdesk_assistant' => $assistant ] )['status'] ?? null );

		return get_option( 'td_helpdesk_settings' );
	}

	/**
	 * @dataProvider keys_of_the_same_workspace
	 */
	public function test_reconnecting_the_same_workspace_keeps_every_setting( string $key ) {
		$this->assertEquals(
			[ 'td_helpdesk_api_key' => $key ] + self::WORKSPACE + self::SITE,
			$this->connect( $key, 'org-1', '' )
		);
	}

	public function keys_of_the_same_workspace(): array {
		return [
			'the key on file' => [ 'KEY-A' ],
			'a new key'       => [ 'KEY-B' ],
		];
	}

	public function test_the_key_on_file_is_enough_when_the_workspace_was_never_recorded() {
		delete_option( 'td_helpdesk_system_info' );

		$this->assertSame( 'inbox-1', $this->connect( 'KEY-A', 'org-1', '' )['td_helpdesk_inbox_id'] );
	}

	public function test_a_different_workspace_drops_only_what_belonged_to_the_old_one() {
		$this->assertEquals(
			[
				'td_helpdesk_api_key'      => 'KEY-B',
				'td_helpdesk_assistant_id' => 'assistant-2',
				'td_helpdesk_inbox_id'     => '',
				'td_knowledgebase_slug'    => '',
			] + self::SITE,
			$this->connect( 'KEY-B', 'org-2', 'assistant-2' )
		);
	}

	public function test_an_unknown_old_workspace_is_treated_as_a_different_one() {
		delete_option( 'td_helpdesk_system_info' );

		$this->assertSame( '', $this->connect( 'KEY-B', 'org-1', '' )['td_helpdesk_inbox_id'] );
	}

	public function test_a_first_connection_starts_from_the_defaults() {
		delete_option( 'td_helpdesk_settings' );

		$settings = $this->connect( 'KEY-A', 'org-1', 'assistant-1' );

		$this->assertSame( 'KEY-A', $settings['td_helpdesk_api_key'] );
		$this->assertSame( 'assistant-1', $settings['td_helpdesk_assistant_id'] );
		$this->assertSame( 0, $settings['td_helpdesk_search_required'] );
		$this->assertSame( [], $settings['td_helpdesk_post_types'] );
	}

	public function test_an_assistant_can_be_stored_before_anything_else_is() {
		delete_option( 'td_helpdesk_settings' );

		$this->post( 'td_save_helpdesk_form', [ 'td_helpdesk_assistant' => 'assistant-1' ] );

		$this->assertSame( 'assistant-1', get_option( 'td_helpdesk_settings' )['td_helpdesk_assistant_id'] );
	}

	/**
	 * jQuery leaves an empty list out of the request altogether, so on the
	 * settings form a missing list is one the admin has just emptied.
	 */
	public function test_the_settings_form_can_still_empty_a_list() {
		$this->post(
			'td_save_helpdesk_form',
			[
				'td_helpdesk_assistant'       => 'assistant-1',
				'td_helpdesk_inbox_id'        => 'inbox-1',
				'td_helpdesk_page_id'         => '17',
				'td_knowledgebase_slug'       => 'help',
				'td_helpdesk_search_required' => '0',
				'td_helpdesk_business_hours'  => '0',
			]
		);

		$settings = get_option( 'td_helpdesk_settings' );

		$this->assertSame( [], $settings['td_helpdesk_post_types'] );
		$this->assertSame( [], $settings['td_user_account_pages'] );
		$this->assertSame( [], $settings['td_assistant_route_list'] );
		$this->assertSame( 0, $settings['td_helpdesk_search_required'] );
	}
}
