<?php
/**
 * "Hide on these pages" compares the page being served with the permalinks the
 * admin picked. Visitors rarely arrive on the bare permalink: ads and
 * newsletters add their own parameters, and a site can live in a subfolder.
 *
 * @package ThriveDesk\Tests
 */

class AssistantHiddenPagesTest extends TD_Ajax_TestCase {

	/** @var string */
	private $request_uri;

	public function set_up() {
		parent::set_up();

		$this->request_uri = $_SERVER['REQUEST_URI'] ?? '';
	}

	public function tear_down() {
		$_SERVER['REQUEST_URI'] = $this->request_uri;

		parent::tear_down();
	}

	private function widget_shows( string $home, array $hidden, string $request_uri ): bool {
		update_option( 'home', $home );
		update_option(
			'td_helpdesk_settings',
			[
				'td_helpdesk_assistant_id' => 'aid123',
				'td_assistant_route_list'  => $hidden,
			]
		);
		$_SERVER['REQUEST_URI'] = $request_uri;

		ob_start();
		\ThriveDesk\Assistants\Assistant::instance()->load_assistant_script();

		return false !== strpos( ob_get_clean(), 'aid123' );
	}

	/**
	 * @dataProvider requests_for_a_hidden_page
	 */
	public function test_the_widget_stays_off_a_hidden_page( string $home, string $hidden, string $request_uri ) {
		$this->assertFalse( $this->widget_shows( $home, [ 'https://shop.test/other/', $hidden ], $request_uri ) );
	}

	public function requests_for_a_hidden_page(): array {
		$root = 'https://shop.test';

		return [
			'the permalink itself'     => [ $root, "$root/help/", '/help/' ],
			'no trailing slash'        => [ $root, "$root/help/", '/help' ],
			'campaign parameters'      => [ $root, "$root/help/", '/help/?utm_source=mail&utm_medium=x' ],
			'a click id'               => [ $root, "$root/help/", '/help/?fbclid=abc' ],
			'a site in a subfolder'    => [ "$root/vi", "$root/vi/help/", '/vi/help/' ],
			'subfolder and parameters' => [ "$root/vi", "$root/vi/help/", '/vi/help/?utm_source=mail' ],
			'the front page'           => [ $root, "$root/", '/?gclid=1' ],
			'plain permalinks'         => [ $root, "$root/?page_id=5", '/?page_id=5&utm_source=mail' ],
			'a non-Latin slug'         => [ $root, "$root/%e1%bb%97-tr%e1%bb%a3/", '/%E1%BB%97-tr%E1%BB%A3/' ],
		];
	}

	/**
	 * @dataProvider requests_for_other_pages
	 */
	public function test_the_widget_shows_everywhere_else( string $home, string $hidden, string $request_uri ) {
		$this->assertTrue( $this->widget_shows( $home, [ $hidden ], $request_uri ) );
	}

	public function requests_for_other_pages(): array {
		$root = 'https://shop.test';

		return [
			'another page'                     => [ $root, "$root/help/", '/pricing/' ],
			'a page below the hidden one'      => [ $root, "$root/help/", '/help/refunds/' ],
			'the same slug on the parent site' => [ "$root/vi", "$root/vi/help/", '/help/' ],
			'another plain permalink'          => [ $root, "$root/?page_id=5", '/?page_id=6' ],
			'a post, front page hidden'        => [ $root, "$root/", '/?p=12' ],
			'a search, front page hidden'      => [ $root, "$root/", '/?s=refund' ],
		];
	}

	public function test_the_widget_shows_when_no_page_is_hidden() {
		$this->assertTrue( $this->widget_shows( 'https://shop.test', [], '/' ) );
		$this->assertTrue( $this->widget_shows( 'https://shop.test', [ '' ], '/' ) );
	}

	public function test_hiding_the_front_page_leaves_custom_post_types_alone() {
		register_post_type( 'td_book', [ 'public' => true ] );

		$shows = $this->widget_shows( 'https://shop.test', [ 'https://shop.test/' ], '/?td_book=dune' );

		unregister_post_type( 'td_book' );

		$this->assertTrue( $shows );
	}

	public function test_a_non_latin_permalink_survives_the_save() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$hidden = [ 'https://shop.test/%e1%bb%97-tr%e1%bb%a3/', 'https://shop.test/?page_id=5' ];
		$_POST  = [
			'nonce' => wp_create_nonce( 'thrivedesk-nonce' ),
			'data'  => [
				'td_helpdesk_api_key'     => '',
				'td_assistant_route_list' => $hidden,
			],
		];

		$this->capture_json(
			static function () {
				\ThriveDesk\Conversations\Conversation::instance()->td_save_helpdesk_form();
			}
		);

		$this->assertSame( $hidden, get_option( 'td_helpdesk_settings' )['td_assistant_route_list'] );
	}
}
