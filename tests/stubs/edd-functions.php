<?php
/**
 * The two Easy Digital Downloads lookups an order's products go through.
 *
 * EDD is not installed in this test environment. As in the real plugin,
 * edd_get_download() answers null for a product that has been deleted.
 *
 * @package ThriveDesk\Tests
 */

if ( ! function_exists( 'edd_get_download' ) ) {

	class TD_Test_EDD_Download {

		/** @var string */
		private $name;

		public function __construct( string $name ) {
			$this->name = $name;
		}

		public function get_name() {
			return $this->name;
		}
	}

	function edd_get_download( $download_id = 0 ) {
		$post = get_post( $download_id );

		return $post ? new TD_Test_EDD_Download( $post->post_title ) : null;
	}

	function edd_get_price_option_name( $download_id = 0, $price_id = 0 ) {
		return '';
	}
}
