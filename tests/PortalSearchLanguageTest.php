<?php

use ThriveDesk\Conversations\Conversation;

class PortalSearchLanguageTest extends WP_UnitTestCase {

	public function tear_down() {
		wp_deregister_script( 'thrivedesk-conversations' );

		parent::tear_down();
	}

	public function site_locales(): array {
		return [
			'language only'               => [ 'vi', 'vi' ],
			'language and country'        => [ 'en_US', 'en' ],
			'language, country, and form' => [ 'de_DE_formal', 'de' ],
		];
	}

	/**
	 * @dataProvider site_locales
	 */
	public function test_the_search_script_is_told_the_site_language( string $locale, string $expected ) {
		add_filter(
			'locale',
			static function () use ( $locale ) {
				return $locale;
			}
		);

		Conversation::instance()->load_scripts();

		$inline = (string) wp_scripts()->get_data( 'thrivedesk-conversations', 'data' );

		$this->assertSame( 1, preg_match( '/var td_objects = (\{.*\});/', $inline, $matches ) );
		$this->assertSame( $expected, json_decode( $matches[1], true )['kb_locale'] ?? null );
	}
}
